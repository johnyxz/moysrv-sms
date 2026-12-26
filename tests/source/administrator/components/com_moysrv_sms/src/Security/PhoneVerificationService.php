<?php
/**
 * MOYSRV SMS — end-to-end phone ownership verification.
 *
 * Coordinates challenge creation, Huawei transport outcome and confirmation.
 * The numeric OTP is never returned to the caller or written to logs.
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
declare(strict_types=1);

namespace MOYSRV\Sms\Security;

use MOYSRV\Sms\Transport\HuaweiSmsResult;
use MOYSRV\Sms\Transport\HuaweiSmsTransport;
use Throwable;

final class PhoneVerificationService
{
    public function __construct(
        private readonly OtpChallengeService $challenges,
        private readonly HuaweiSmsTransport $transport,
        private readonly bool $enabled = true,
        private readonly bool $testMode = false
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function request(int $userId, string $phone, string $ipAddress): array
    {
        $issued = $this->challenges->issue($userId, $phone, $ipAddress, 'phone_verify');
        if (($issued['status'] ?? '') !== 'created') {
            return $issued;
        }

        $challengeId = (string) $issued['challenge_id'];
        $code = (string) $issued['code'];
        $message = 'Код подтверждения MOYSRV: ' . $code . '. Срок действия — 5 минут. Никому не сообщайте этот код.';

        try {
            $result = $this->transport->send($phone, $message, $this->enabled, $this->testMode);
        } catch (Throwable) {
            // If transport execution throws, it may have happened after the
            // helper accepted the request. Never retry automatically.
            $this->challenges->recordDispatchResult($challengeId, $userId, HuaweiSmsResult::UNKNOWN);
            return [
                'status' => 'unknown',
                'challenge_id' => $challengeId,
                'expires_at' => $issued['expires_at'] ?? null,
                'message' => 'Результат отправки неизвестен. Автоматической повторной отправки не будет.',
            ];
        }

        $recorded = $this->challenges->recordDispatchResult($challengeId, $userId, $result->status);

        return [
            'status' => $result->status,
            'challenge_id' => $challengeId,
            'expires_at' => $issued['expires_at'] ?? null,
            'message' => $result->message,
            'dispatch_recorded' => ($recorded['status'] ?? '') === $result->status,
        ];
    }

    /**
     * Confirms the phone and writes it to the encrypted registry in the same
     * transaction that consumes the OTP challenge.
     *
     * @return array<string,mixed>
     */
    public function confirm(int $userId, string $challengeId, string $phone, string $code): array
    {
        return $this->challenges->verifyAndRegisterPhone($challengeId, $userId, $code, $phone);
    }
}
