<?php

namespace App\Jobs\Security;

use App\Models\Client;
use App\Models\ConnectedAccount;
use App\Models\PmConnection;
use App\Services\Configuration\ClientConfigurationManager;
use App\Services\Security\CustomerIdentityHasher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ApplyKeyRotationEnvelopeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 120;

    /**
     * @param  array<int, array<string, mixed>>  $sealedItems
     */
    public function __construct(
        public readonly string $envelopeId,
        public readonly array $sealedItems
    ) {
        $this->onQueue('default');
    }

    public function handle(
        ClientConfigurationManager $configManager,
        CustomerIdentityHasher $hasher
    ): void {
        $resultCacheKey = "forge:key_reencrypt_result:{$this->envelopeId}";
        $envelopeCacheKey = "forge:key_reencrypt_envelope:{$this->envelopeId}";

        $envelope = Cache::pull($envelopeCacheKey);
        if (! is_array($envelope) || empty($envelope['public_key']) || empty($envelope['sealed_secret_key'])) {
            Cache::put($resultCacheKey, [
                'status'       => 'failed',
                'error'        => 'Envelope missing or expired in cache.',
                'completed_at' => now()->toIso8601String(),
            ], now()->addMinutes(30));

            throw new \RuntimeException('Key rotation envelope missing or expired.');
        }

        $secretKey = null;
        $publicKey = null;
        $keypair = null;

        try {
            $secretKey = base64_decode(Crypt::decryptString((string) $envelope['sealed_secret_key']), true);
            $publicKey = base64_decode((string) $envelope['public_key'], true);

            if (! is_string($secretKey) || ! is_string($publicKey) || strlen($secretKey) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES || strlen($publicKey) !== SODIUM_CRYPTO_BOX_PUBLICKEYBYTES) {
                throw new \RuntimeException('Invalid envelope keypair material.');
            }

            $keypair = sodium_crypto_box_keypair_from_secretkey_and_publickey($secretKey, $publicKey);

            $counts = [
                'client_hmac'             => 0,
                'pm_tempo_token'          => 0,
                'connected_account_array' => 0,
            ];
            $verifiedHmacClients = [];

            DB::transaction(function () use ($keypair, $configManager, $hasher, &$counts, &$verifiedHmacClients) {
                foreach ($this->sealedItems as $item) {
                    $type = (string) ($item['type'] ?? '');
                    $id = (int) ($item['id'] ?? 0);
                    $sealed = base64_decode((string) ($item['sealed_b64'] ?? ''), true);

                    if ($id <= 0 || ! is_string($sealed) || $sealed === '') {
                        throw new \RuntimeException("Invalid sealed item payload for type [{$type}] id [{$id}].");
                    }

                    $plain = sodium_crypto_box_seal_open($sealed, $keypair);
                    if (! is_string($plain) || $plain === '') {
                        throw new \RuntimeException("Unable to open sealed payload for type [{$type}] id [{$id}].");
                    }

                    try {
                        if ($type === 'client_hmac') {
                            $verifyCid = $item['verify_cid'] ?? null;
                            $expectedHash = $item['expected_hash'] ?? null;
                            if ($verifyCid !== null && $expectedHash !== null) {
                                $computed = hash_hmac('sha256', 'cid:' . trim((string) $verifyCid), $plain);
                                if (! hash_equals((string) $expectedHash, $computed)) {
                                    throw new \RuntimeException("HMAC verification mismatch for client {$id} prior to re-encryption.");
                                }
                            }

                            $client = Client::findOrFail($id);
                            $configManager->updateClientMonitoringConfig(
                                $client,
                                ['identity_hmac_key' => Crypt::encryptString($plain)],
                                source: 'production_key_reencryption',
                                actorUserId: null,
                                ipAddress: null
                            );

                            $freshClient = Client::findOrFail($id);
                            $decryptedBack = $hasher->getClientHmacKey($freshClient);
                            if (! hash_equals($plain, $decryptedBack)) {
                                throw new \RuntimeException("Post-write HMAC roundtrip verification failed for client {$id}.");
                            }

                            $counts['client_hmac']++;
                            $verifiedHmacClients[] = $id;
                        } elseif ($type === 'pm_tempo_token') {
                            $pm = PmConnection::findOrFail($id);
                            $pm->tempo_api_token = $plain;
                            $pm->save();

                            $freshPm = PmConnection::findOrFail($id);
                            if (! hash_equals(trim($plain), (string) $freshPm->tempo_api_token)) {
                                throw new \RuntimeException("Post-write Tempo token roundtrip failed for pm_connection {$id}.");
                            }

                            $counts['pm_tempo_token']++;
                        } elseif ($type === 'connected_account_array') {
                            $decoded = json_decode($plain, true);
                            if (! is_array($decoded) || empty($decoded)) {
                                throw new \RuntimeException("Decoded credentials array invalid for connected_account {$id}.");
                            }

                            $updated = DB::table('connected_accounts')
                                ->where('id', $id)
                                ->update([
                                    'credentials_json' => Crypt::encryptString(json_encode($decoded, JSON_UNESCAPED_SLASHES)),
                                    'updated_at'       => now(),
                                ]);

                            if ($updated < 1 && ! DB::table('connected_accounts')->where('id', $id)->exists()) {
                                throw new \RuntimeException("ConnectedAccount {$id} not found during key rotation.");
                            }

                            $freshCa = ConnectedAccount::findOrFail($id);
                            if (! is_array($freshCa->credentials_json) || empty($freshCa->credentials_json)) {
                                throw new \RuntimeException("Post-write ConnectedAccount roundtrip failed for {$id}.");
                            }

                            $counts['connected_account_array']++;
                        } else {
                            throw new \RuntimeException("Unsupported sealed item type [{$type}].");
                        }
                    } finally {
                        if (function_exists('sodium_memzero')) {
                            sodium_memzero($plain);
                        }
                    }
                }
            });

            Cache::put($resultCacheKey, [
                'status'                      => 'success',
                'counts'                      => $counts,
                'hmac_hash_verified_clients'  => $verifiedHmacClients,
                'completed_at'                => now()->toIso8601String(),
            ], now()->addMinutes(30));

            Log::info('ApplyKeyRotationEnvelopeJob: re-encryption completed cleanly', [
                'envelope_id'                => $this->envelopeId,
                'counts'                     => $counts,
                'hmac_hash_verified_clients' => $verifiedHmacClients,
            ]);
        } catch (\Throwable $e) {
            Cache::put($resultCacheKey, [
                'status'       => 'failed',
                'error'        => $e->getMessage(),
                'completed_at' => now()->toIso8601String(),
            ], now()->addMinutes(30));

            Log::error('ApplyKeyRotationEnvelopeJob: re-encryption failed', [
                'envelope_id' => $this->envelopeId,
                'error'       => $e->getMessage(),
            ]);

            throw $e;
        } finally {
            if (function_exists('sodium_memzero')) {
                if (is_string($secretKey)) {
                    sodium_memzero($secretKey);
                }
                if (is_string($keypair)) {
                    sodium_memzero($keypair);
                }
            }
        }
    }
}
