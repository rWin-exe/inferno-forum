<?php

declare(strict_types=1);

namespace Inferno\Validation;

use Inferno\Http\Exception\ValidationException;
use Inferno\Support\Str;
use Inferno\Support\Value;
use Inferno\View\Runtime;

/**
 * Validates and normalises untrusted input against declarative fields.
 * Returns clean, typed values or throws a ValidationException carrying one
 * translated message per invalid field.
 */
final class Validator
{
    /**
     * @param array<array-key, mixed> $input keys can be integers, as in $_POST
     * @param array<string, Field> $fields
     */
    public static function validate(array $input, array $fields): ValidInput
    {
        $clean = [];
        $errors = [];
        $submitted = [];

        foreach ($fields as $name => $field) {
            [$value, $error] = self::check($field, $input[$name] ?? null, $input);
            if ($error !== null) {
                $errors[$name] = $error;
            } else {
                $clean[$name] = $value;
            }
            if (array_key_exists($name, $input)) {
                $submitted[$name] = $input[$name];
            }
        }

        if ($errors !== []) {
            throw new ValidationException($errors, $submitted);
        }
        return new ValidInput($clean);
    }

    /** An address mail can be delivered to: international names allowed, and a domain with a dot. */
    public static function isEmail(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) !== false
            && str_contains(substr($email, (int) strrpos($email, '@')), '.');
    }

    /**
     * @param array<array-key, mixed> $input
     * @return array{0: string|int|bool|list<int>|null, 1: ?string}
     */
    private static function check(Field $field, mixed $raw, array $input): array
    {
        if ($field->type === FieldType::Boolean) {
            return [$raw === null ? (bool) $field->default : filter_var($raw, FILTER_VALIDATE_BOOLEAN), null];
        }
        if ($field->type === FieldType::IntegerList) {
            $list = is_array($raw) ? $raw : ($raw === null || $raw === '' ? [] : explode(',', Value::string($raw)));
            $ints = array_values(array_unique(array_map(intval(...), array_filter($list, static fn (mixed $v): bool => is_numeric($v)))));
            if ($field->required && $ints === []) {
                return [null, self::message('validation.required')];
            }
            return [$ints, null];
        }
        if (is_array($raw) || is_object($raw)) {
            return [null, self::message('validation.invalid')];
        }

        $string = Value::string($raw);
        if ($field->type !== FieldType::Secret) {
            $string = mb_trim(Str::clean($string, $field->multiline));
        }

        if ($string === '') {
            if ($field->required) {
                return [null, self::message('validation.required')];
            }
            return [$field->default ?? ($field->type === FieldType::Integer ? null : ''), null];
        }

        switch ($field->type) {
            case FieldType::Integer:
                if (filter_var($string, FILTER_VALIDATE_INT) === false) {
                    return [null, self::message('validation.integer')];
                }
                $int = (int) $string;
                if ($field->min !== null && $int < $field->min) {
                    return [null, self::message('validation.min_value', ['min' => $field->min])];
                }
                if ($field->max !== null && $int > $field->max) {
                    return [null, self::message('validation.max_value', ['max' => $field->max])];
                }
                return [$int, null];

            case FieldType::Email:
                $string = mb_strtolower($string);
                if (!self::isEmail($string)) {
                    return [null, self::message('validation.email')];
                }
                break;

            case FieldType::Url:
                $url = \Uri\WhatWg\Url::parse($string);
                if ($url === null || !in_array($url->getScheme(), ['http', 'https'], true)) {
                    return [null, self::message('validation.url')];
                }
                $string = $url->toAsciiString();
                break;

            case FieldType::Choice:
                if (!in_array($string, $field->choices ?? [], true)) {
                    return [null, self::message('validation.invalid')];
                }
                return [$string, null];

            default:
                break;
        }

        $length = $field->length($string);
        if ($field->min !== null && $length < $field->min) {
            return [null, self::message('validation.min_length', ['min' => $field->min])];
        }
        if ($field->max !== null && $length > $field->max) {
            return [null, self::message('validation.max_length', ['max' => $field->max])];
        }
        if ($field->pattern !== null && preg_match($field->pattern, $string) !== 1) {
            return [null, self::message($field->patternMessage ?? 'validation.invalid')];
        }
        if ($field->confirmedBy !== null && $string !== Value::string($input[$field->confirmedBy] ?? null)) {
            return [null, self::message('validation.confirmed')];
        }

        return [$string, null];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function message(string $key, array $arguments = []): string
    {
        return Runtime::translator()->get($key, $arguments);
    }
}
