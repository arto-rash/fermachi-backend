<?php

namespace App\Services\Sima;

use RuntimeException;

/** SIMA refused, timed out, or the member declined the confirmation. */
class SimaException extends RuntimeException {}
