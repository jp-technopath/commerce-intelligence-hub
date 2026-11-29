<?php

namespace App\Console\Commands;

use App\Jobs\Security\ApplyKeyRotationEnvelopeJob;
use App\Jobs\Security\PrepareKeyRotationEnvelopeJob;
use Illuminate\Console\Command;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReencryptKeyEnvelopeCommand extends Command
{
    protected $signature = 'forge:reencrypt-key-envelope
                            {--prepare : Dispatch worker job to create an ephemeral public-key envelope}
                            {--seal-and-dispatch= : Envelope ID to seal local-key ciphertexts into and dispatch worker re-encryption}
                            {--status= : Envelope ID to check re-encryption receipt status}';

    protected $description = 'Zero-plaintext-exposure ephemeral envelope re-encryption for database ciphertexts encrypted under a prior APP_KEY';

    public function handle(): int
    {
        if ($this->option('prepare')) {
            $envelopeId = (string) Str::uuid();
            PrepareKeyRotationEnvelopeJob::dispatch($envelopeId);
            $this->line($envelopeId);

            return self::SUCCESS;
        }

        if ($statusId = $this->option('status')) {
            $res = Cache::get("forge:key_reencrypt_result:{$statusId}");
            if (! $res) {
                $env = Cache::get("forge:key_reencrypt_envelope:{$statusId}");
                $this->line(json_encode([
                    'envelope_id' => $statusId,
                    'status'      => $env ? 'envelope_ready_awaiting_dispatch' : 'pending_or_expired',
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

                return self::SUCCESS;
            }

            $this->line(json_encode(array_merge(['envelope_id' => $statusId], $res), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($envelopeId = $this->option('seal-and-dispatch')) {
            $envelope = Cache::get("forge:key_reencrypt_envelope:{$envelopeId}");
            if (! is_array($envelope) || empty($envelope['public_key'])) {
                $this->error("Envelope [{$envelopeId}] not found or not yet prepared by worker.");

                return self::FAILURE;
            }

            $publicKey = base64_decode((string) $envelope['public_key'], true);
            if (! is_string($publicKey) || strlen($publicKey) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
                $this->error('Envelope public key is malformed.');

                return self::FAILURE;
            }

            $rawAppKey = (string) config('app.key');
            $binaryKey = str_starts_with($rawAppKey, 'base64:')
                ? base64_decode(substr($rawAppKey, 7), true)
                : $rawAppKey;

            if (! is_string($binaryKey) || $binaryKey === '') {
                $this->error('Local APP_KEY is unavailable.');

                return self::FAILURE;
            }

            $localEncrypter = new Encrypter($binaryKey, (string) config('app.cipher', 'AES-256-CBC'));

            // Capture encrypted ciphertext backup before dispatching rotation (zero plaintext written)
            $backupDir = storage_path('app/private/security-quarantine/key-reencryption-2026-11-29');
            if (! is_dir($backupDir)) {
                mkdir($backupDir, 0700, true);
            } else {
                @chmod($backupDir, 0700);
            }

            $clients = DB::table('clients')->whereIn('id', [1, 2, 5])->get(['id', 'monitoring_config']);
            $pms = DB::table('pm_connections')->whereIn('id', [32, 51, 52, 53, 54])->get(['id', 'configuration_json']);
            $ca9 = DB::table('connected_accounts')->where('id', 9)->first(['id', 'credentials_json']);

            $backupPayload = [
                'captured_at'        => now()->toIso8601String(),
                'envelope_id'        => $envelopeId,
                'clients'            => $clients->map(fn ($c) => ['id' => $c->id, 'identity_hmac_key_ciphertext' => (json_decode((string) $c->monitoring_config, true) ?: [])['identity_hmac_key'] ?? null])->values()->all(),
                'pm_connections'     => $pms->map(fn ($p) => ['id' => $p->id, 'tempo_api_token_ciphertext' => (json_decode((string) $p->configuration_json, true) ?: [])['tempo_api_token'] ?? null])->values()->all(),
                'connected_accounts' => $ca9 ? [['id' => $ca9->id, 'credentials_json_ciphertext' => $ca9->credentials_json]] : [],
            ];
            $backupPath = $backupDir . '/pre_reencryption_ciphertexts.json.gz';
            file_put_contents($backupPath, gzencode(json_encode($backupPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), 9));
            @chmod($backupPath, 0600);

            $sealedItems = [];

            foreach ($clients as $c) {
                $mc = json_decode((string) $c->monitoring_config, true) ?: [];
                $cipher = $mc['identity_hmac_key'] ?? null;
                if (! is_string($cipher) || $cipher === '') {
                    continue;
                }
                $plain = $localEncrypter->decryptString($cipher);
                $sampleOrder = DB::table('commerce_orders')
                    ->where('client_id', $c->id)
                    ->whereNotNull('registered_customer_id')
                    ->where('registered_customer_id', '!=', '')
                    ->whereNotNull('customer_identity_hash')
                    ->first(['registered_customer_id', 'customer_identity_hash']);

                if ($sampleOrder) {
                    $computed = hash_hmac('sha256', 'cid:' . trim((string) $sampleOrder->registered_customer_id), $plain);
                    if (! hash_equals((string) $sampleOrder->customer_identity_hash, $computed)) {
                        throw new \RuntimeException("Local HMAC verification failed for client {$c->id}; aborting.");
                    }
                }

                $sealed = sodium_crypto_box_seal($plain, $publicKey);
                if (function_exists('sodium_memzero')) {
                    sodium_memzero($plain);
                }

                $sealedItems[] = [
                    'type'          => 'client_hmac',
                    'id'            => (int) $c->id,
                    'sealed_b64'    => base64_encode($sealed),
                    'verify_cid'    => $sampleOrder?->registered_customer_id,
                    'expected_hash' => $sampleOrder?->customer_identity_hash,
                ];
            }

            foreach ($pms as $p) {
                $cfg = json_decode((string) $p->configuration_json, true) ?: [];
                $cipher = $cfg['tempo_api_token'] ?? null;
                if (! is_string($cipher) || $cipher === '') {
                    continue;
                }
                $plain = $localEncrypter->decryptString($cipher);
                $sealed = sodium_crypto_box_seal($plain, $publicKey);
                if (function_exists('sodium_memzero')) {
                    sodium_memzero($plain);
                }

                $sealedItems[] = [
                    'type'       => 'pm_tempo_token',
                    'id'         => (int) $p->id,
                    'sealed_b64' => base64_encode($sealed),
                ];
            }

            if ($ca9 && ! empty($ca9->credentials_json)) {
                $decryptedRaw = $localEncrypter->decryptString((string) $ca9->credentials_json);
                $plainArr = json_decode($decryptedRaw, true);
                if (function_exists('sodium_memzero') && is_string($decryptedRaw)) {
                    sodium_memzero($decryptedRaw);
                }

                if (! is_array($plainArr)) {
                    $plainArr = $localEncrypter->decrypt((string) $ca9->credentials_json, true);
                }

                if (! is_array($plainArr)) {
                    throw new \RuntimeException('Failed to decrypt ConnectedAccount #9 credentials array.');
                }
                $plainJson = json_encode($plainArr, JSON_UNESCAPED_SLASHES);
                $sealed = sodium_crypto_box_seal($plainJson, $publicKey);
                if (function_exists('sodium_memzero')) {
                    sodium_memzero($plainJson);
                }

                $sealedItems[] = [
                    'type'       => 'connected_account_array',
                    'id'         => (int) $ca9->id,
                    'sealed_b64' => base64_encode($sealed),
                ];
            }

            ApplyKeyRotationEnvelopeJob::dispatch($envelopeId, $sealedItems);

            $this->info(sprintf('Dispatched ApplyKeyRotationEnvelopeJob (%d sealed items) for envelope %s', count($sealedItems), $envelopeId));

            return self::SUCCESS;
        }

        $this->error('Specify one of --prepare, --seal-and-dispatch={id}, or --status={id}.');

        return self::FAILURE;
    }
}
