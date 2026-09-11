<?php

namespace App\Services\Sima;

/** The signed identity SIMA returns once the member confirms. */
final class SimaIdentity
{
    public function __construct(
        /** The provider's certificate reference, kept for the audit trail. */
        public readonly string $reference,
        /** The legal name on the certificate. */
        public readonly string $name,
    ) {}
}
