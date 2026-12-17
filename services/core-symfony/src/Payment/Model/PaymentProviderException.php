<?php

declare(strict_types=1);

namespace App\Payment\Model;

/** The PSP call failed (network, 5xx, rejected request). */
final class PaymentProviderException extends \RuntimeException
{
}
