<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What a member of staff is in the hotel (§14).
 *
 * Four, because that is how many different jobs touch the panel in a
 * small hotel, and each one is a strict superset of the one below it —
 * there is no matrix to misconfigure. The areas themselves are named in
 * App\Support\Security\Access.
 */
enum Role: string
{
    case Owner = 'owner';
    case Manager = 'manager';
    case Reception = 'reception';
    case Housekeeping = 'housekeeping';

    /**
     * @return list<string>
     */
    public function areas(): array
    {
        return match ($this) {
            self::Owner => ['self', 'housekeeping', 'desk', 'manage', 'system'],
            self::Manager => ['self', 'housekeeping', 'desk', 'manage'],
            self::Reception => ['self', 'housekeeping', 'desk'],
            self::Housekeeping => ['self', 'housekeeping'],
        };
    }

    public function may(string $area): bool
    {
        return in_array($area, $this->areas(), true);
    }

    public function label(): string
    {
        return (string) __('admin.role_'.$this->value);
    }
}
