<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A payment provider (e.g. United Payment) refused a request or was unreachable.
 * Surfaced to the caller as a 503 so the client can offer a retry rather than
 * silently failing a payment.
 */
class PaymentGatewayException extends RuntimeException {}
