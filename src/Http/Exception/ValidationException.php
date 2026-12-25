<?php

declare(strict_types=1);

namespace Inferno\Http\Exception;

/**
 * Carries field-level validation errors back to the form (or as 422 JSON).
 */
final class ValidationException extends HttpException
{
    /**
     * @param array<string, string> $errors field => message
     * @param array<string, mixed> $input previously submitted values (sanitised)
     * @param string $anchor the id of the form's place in its page, for a form that is not at the top
     */
    public function __construct(public readonly array $errors, public readonly array $input = [], public readonly string $anchor = '')
    {
        parent::__construct(422, array_first($errors) ?? 'The submitted data is invalid.', phrase: $errors === [] ? 'errors.message_422' : null);
    }

    /** The same errors, shown where the form is in its page. */
    public function at(string $anchor): self
    {
        return new self($this->errors, $this->input, $anchor);
    }
}
