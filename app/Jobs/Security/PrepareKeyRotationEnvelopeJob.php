<?php

namespace App\Jobs\Security;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

class PrepareKeyRotationEnvelopeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 60;

    public function __construct(
        public readonly string $envelopeId
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        if (! function_exists('sodium_crypto_box_keypair')) {
            throw new \RuntimeException('Sodium extension is required for key rotation envelope.');
        }

        $keypair = sodium_crypto_box_keypair();
        $publicKey = sodium_crypto_box_publickey($keypair);
        $secretKey = sodium_crypto_box_secretkey($keypair);

        try {
            $cacheKey = "forge:key_reencrypt_envelope:{$this->envelopeId}";
            Cache::put($cacheKey, [
                'public_key'        => base64_encode($publicKey),
                'sealed_secret_key' => Crypt::encryptString(base64_encode($secretKey)),
                'created_at'        => now()->toIso8601String(),
            ], now()->addMinutes(5));

            Log::info('PrepareKeyRotationEnvelopeJob: ephemeral envelope ready', [
                'envelope_id' => $this->envelopeId,
            ]);
        } finally {
            if (function_exists('sodium_memzero')) {
                sodium_memzero($secretKey);
                sodium_memzero($keypair);
            }
        }
    }
}
