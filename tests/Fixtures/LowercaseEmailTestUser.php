<?php

namespace Escalated\Laravel\Tests\Fixtures;

class LowercaseEmailTestUser extends TestUser
{
    public function setEmailAttribute(string $email): void
    {
        $this->attributes['email'] = strtolower($email);
    }
}
