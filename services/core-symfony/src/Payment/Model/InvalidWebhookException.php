<?php

declare(strict_types=1);

namespace App\Payment\Model;

/** Webhook not authentic or not understood: answered with 400, never processed. */
final class InvalidWebhookException extends \RuntimeException
{
}
