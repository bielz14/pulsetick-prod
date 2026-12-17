<?php

declare(strict_types=1);

namespace App\Service;

final readonly class JanitorReport
{
    public function __construct(
        public int $expiredOrders,
        public int $releasedSeats,
        public int $purgedProcessedMessages,
        public int $purgedRefreshTokens = 0,
    ) {
    }

    /** @return array{expiredOrders: int, releasedSeats: int, purgedProcessedMessages: int, purgedRefreshTokens: int} */
    public function toArray(): array
    {
        return [
            'expiredOrders' => $this->expiredOrders,
            'releasedSeats' => $this->releasedSeats,
            'purgedProcessedMessages' => $this->purgedProcessedMessages,
            'purgedRefreshTokens' => $this->purgedRefreshTokens,
        ];
    }
}
