<?php

declare(strict_types=1);

namespace RoundlyConsulting\Tags\Exceptions;

use RoundlyConsulting\Tags\Support\Messages;

/**
 * A second definition of one type name. A host adjusts another package's type through
 * `Tags::extend()` or `tags.overrides`, never by defining it again.
 */
final class TagTypeAlreadyDefinedException extends TagsException
{
    /**
     * How a host adjusts a type, as the messages' `:extend` and `:overrides` (the Rust twin
     * shares the lines and names its own API).
     *
     * @var array{extend: string, overrides: string}
     */
    public const array HOWTO = ['extend' => 'Tags::extend()', 'overrides' => 'tags.overrides'];

    public static function twice(string $type, string $first, string $second): self
    {
        return new self(Messages::get('messages.type_already_defined', ['type' => $type, 'first' => $first, 'second' => $second, ...self::HOWTO]));
    }

    public function errorCode(): string
    {
        return 'type_already_defined';
    }

    public function status(): int
    {
        return 500;
    }
}
