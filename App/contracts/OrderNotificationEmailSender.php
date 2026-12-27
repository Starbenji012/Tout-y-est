<?php

declare(strict_types=1);

namespace App\Contracts;

interface OrderNotificationEmailSender
{
    public function sendOrderNotification(string $email, string $name, string $subject, string $body): bool;
}
