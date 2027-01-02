<?php
declare(strict_types=1);

namespace App\Contracts;

interface AdminInvitationSender
{
    public function sendAdminInvitation(string $email, string $name, string $token): bool;
}
