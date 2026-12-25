<?php

namespace App\Mail;

class PasswordResetCode extends VerificationCode
{
    protected string $purpose = 'choose a new password';

    protected string $otherwise = 'If you didn’t ask for this, ignore this email. Your password stays the same.';
}
