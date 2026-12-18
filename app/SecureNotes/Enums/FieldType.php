<?php

declare(strict_types=1);

namespace App\SecureNotes\Enums;

/**
 * The kinds of field a project template can give a project's info.
 */
enum FieldType: string
{
    case Text = 'text';
    case LongText = 'long_text';
    case List = 'list';
    case Table = 'table';

    public function label(): string
    {
        return match ($this) {
            self::Text => 'text',
            self::LongText => 'long text',
            self::List => 'list',
            self::Table => 'table',
        };
    }

    public function explanation(): string
    {
        return match ($this) {
            self::Text => 'one line, such as a company name',
            self::LongText => 'markdown, such as what a customer runs',
            self::List => 'a list of lines, such as local folders or tenants',
            self::Table => 'named columns with rows, such as contacts or Toggl bookings',
        };
    }
}
