<?php
/**
 * MOYSRV SMS — Huawei transport result.
 *
 * MOYSRV modifications Copyright (C) 2026 MOYSRV.
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\\Sms\\Transport;

final class HuaweiSmsResult
{
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';
    public const UNKNOWN = 'unknown';
    public const DISABLED = 'disabled';

    public function __construct(
        public readonly string $status,
        public readonly string $message,
        public readonly ?int $exitCode = null,
        public readonly bool $retryable = false
    ) {
    }

    public function accepted(): bool
    {
        return $this->status === self::ACCEPTED;
    }
}
