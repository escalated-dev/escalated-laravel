<?php

namespace Escalated\Laravel\Tests\Fixtures;

use Illuminate\Contracts\Auth\MustVerifyEmail;

class VerifiableTestUser extends TestUser implements MustVerifyEmail
{
    public static int $sent = 0;

    public function sendEmailVerificationNotification(): void
    {
        static::$sent++;
    }
}
