<?php

namespace Core;

class Validator {

    private array $data;
    private array $rules;
    private array $errors = [];

    public function __construct(array $data, array $rules) {
        $this->data  = $data;
        $this->rules = $rules;
    }

    public function passes(): bool {
        foreach ($this->rules as $field => $ruleString) {
            $rules = explode('|', $ruleString);
            $value = $this->data[$field] ?? null;

            foreach ($rules as $rule) {
                [$ruleName, $param] = array_pad(explode(':', $rule, 2), 2, null);
                $error = $this->applyRule($field, $value, $ruleName, $param);
                if ($error !== null) {
                    $this->errors[$field][] = $error;
                    break;   
                }
            }
        }
        return empty($this->errors);
    }

    public function fails(): bool {
        return !$this->passes();
    }

    public function errors(): array {
        return $this->errors;
    }

    private function applyRule(string $field, mixed $value, string $rule, ?string $param): ?string {
        $label = ucwords(str_replace('_', ' ', $field));

        switch ($rule) {
            case 'required':
                if ($value === null || $value === '' || (is_array($value) && empty($value))) {
                    return "$label is required.";
                }
                break;

            case 'nullable':
                if ($value === null || $value === '') {
                    return null;  
                }
                break;

            case 'string':
                if ($value !== null && !is_string($value)) {
                    return "$label must be a string.";
                }
                break;

            case 'integer':
                if ($value !== null && !filter_var($value, FILTER_VALIDATE_INT)) {
                    return "$label must be an integer.";
                }
                break;

            case 'numeric':
                if ($value !== null && !is_numeric($value)) {
                    return "$label must be a number.";
                }
                break;

            case 'boolean':
                if ($value !== null && !in_array($value, [true, false, 1, 0, '1', '0'], true)) {
                    return "$label must be a boolean.";
                }
                break;

            case 'email':
                if ($value !== null && !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                    return "$label must be a valid email address.";
                }
                break;

            case 'url':
                if ($value !== null && !filter_var($value, FILTER_VALIDATE_URL)) {
                    return "$label must be a valid URL.";
                }
                break;

            case 'min':
                if ($value !== null) {
                    if (is_string($value) && mb_strlen($value) < (int) $param) {
                        return "$label must be at least $param characters.";
                    }
                    if (is_numeric($value) && (float) $value < (float) $param) {
                        return "$label must be at least $param.";
                    }
                }
                break;

            case 'max':
                if ($value !== null) {
                    if (is_string($value) && mb_strlen($value) > (int) $param) {
                        return "$label must not exceed $param characters.";
                    }
                    if (is_numeric($value) && (float) $value > (float) $param) {
                        return "$label must not exceed $param.";
                    }
                }
                break;

            case 'in':
                $allowed = explode(',', $param ?? '');
                if ($value !== null && !in_array($value, $allowed, true)) {
                    return "$label must be one of: " . implode(', ', $allowed) . ".";
                }
                break;

            case 'confirmed':
                $confirm = $this->data["{$field}_confirmation"] ?? null;
                if ($value !== $confirm) {
                    return "$label confirmation does not match.";
                }
                break;

            case 'date':
                if ($value !== null && strtotime((string) $value) === false) {
                    return "$label must be a valid date.";
                }
                break;

            case 'regex':
                if ($value !== null && !preg_match($param, (string) $value)) {
                    return "$label format is invalid.";
                }
                break;

            case 'array':
                if ($value !== null && !is_array($value)) {
                    return "$label must be an array.";
                }
                break;

            case 'unique':
                // Format: unique:table,column
                [$table, $column] = explode(',', $param ?? ',');
                if ($value !== null) {
                    $db    = \Database::getInstance();
                    $count = $db->count($table, "`$column` = ?", [$value]);
                    if ($count > 0) {
                        return "$label is already taken.";
                    }
                }
                break;

            case 'exists':

                [$table, $column] = explode(',', $param ?? ',');
                if ($value !== null) {
                    $db    = \Database::getInstance();
                    $count = $db->count($table, "`$column` = ?", [$value]);
                    if ($count === 0) {
                        return "$label does not exist.";
                    }
                }
                break;
        }

        return null;
    }

    public static function make(array $data, array $rules): self {
        return new self($data, $rules);
    }
}