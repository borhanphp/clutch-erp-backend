<?php

namespace App\Enums;

enum Role: string
{
    case SuperAdmin = 'super_admin';
    case CompanyAdmin = 'company_admin';
    case BranchManager = 'branch_manager';
    case Staff = 'staff';

    public function label(): string
    {
        return match ($this) {
            self::SuperAdmin => 'Super Admin',
            self::CompanyAdmin => 'Company Admin',
            self::BranchManager => 'Branch Manager',
            self::Staff => 'Staff',
        };
    }

    /**
     * Higher rank means broader authority.
     */
    public function rank(): int
    {
        return match ($this) {
            self::SuperAdmin => 4,
            self::CompanyAdmin => 3,
            self::BranchManager => 2,
            self::Staff => 1,
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
