<?php

namespace App\Support;

/**
 * The six built-in tenant roles. Every tenant is seeded with its own copy of
 * these (roles are tenant-owned — spatie's "teams" mode keyed on tenant_id), so
 * one restaurant editing `cashier` never touches another's.
 *
 * Tenants may add roles of their own beyond this list; these six are the ones
 * that always exist, are marked `is_system`, and cannot be renamed or deleted.
 * All roles use the default 'web' guard for spatie/laravel-permission.
 */
class Roles
{
    public const ADMIN = 'admin';
    public const MANAGER = 'manager';
    public const CASHIER = 'cashier';
    public const KITCHEN = 'kitchen';
    public const WAITER = 'waiter';
    public const STOREKEEPER = 'storekeeper';

    public const GUARD = 'web';

    /** @return array<int, string> */
    public static function all(): array
    {
        return [
            self::ADMIN,
            self::MANAGER,
            self::CASHIER,
            self::KITCHEN,
            self::WAITER,
            self::STOREKEEPER,
        ];
    }
    public static function label(string $role): string
    {
        return match ($role) {
            self::MANAGER => 'Branch owner',
            default => ucfirst(str_replace(['_', '-'], ' ', $role)),
        };
    }
    public const PREVIOUS_DESCRIPTIONS = [
        self::MANAGER => [
            'Runs the restaurant day to day — sales, stock, staff and reports. Cannot manage logins.',
            'Full restaurant access for the assigned branches. Cannot manage branches.',
        ],
    ];

    /**
     * What each built-in role is for, shown under its name on the Roles screen
     * so an owner picking a role for a new hire knows what they are handing over.
     */
    public static function describe(string $role): ?string
    {
        return match ($role) {
            self::ADMIN => 'Full access to everything, including users and permissions. Always has every permission.',
            self::MANAGER => 'Full access to everything in their assigned branches, except managing branches.',
            self::CASHIER => 'Works the till and the cash drawer, and can seat and bill tables.',
            self::KITCHEN => 'Kitchen display and prep, plus recording wastage.',
            self::WAITER => 'Takes orders at the table and sends them to the kitchen.',
            self::STOREKEEPER => 'Stock, purchasing, wastage and counts.',
            default => null,
        };
    }
}