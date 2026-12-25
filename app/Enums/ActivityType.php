<?php

namespace App\Enums;

enum ActivityType: string
{
    case Registered = 'registered';
    case Login = 'login';
    case LoginFailed = 'login_failed';
    case PasswordChanged = 'password_changed';

    /** A blocked phone or address tried to get in. */
    case Blocked = 'blocked';

    /** Many wrong passwords for one account, or from one address. */
    case PasswordGuessing = 'password_guessing';

    /** One phone is used with several accounts. */
    case ManyAccounts = 'many_accounts';

    /** The app was not signed with our key, so someone changed it. */
    case ModifiedApp = 'modified_app';

    /** The app used Premium tools while the account had no Premium. */
    case PremiumWithoutAccess = 'premium_without_access';

    public function isUnusual(): bool
    {
        return ! in_array($this, [self::Registered, self::Login, self::LoginFailed, self::PasswordChanged], true);
    }
}
