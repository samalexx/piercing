<?php

/**
 * Global helper functions
 */

function getAuthType(): string
{
    return 'session';
}

function sanitize(string $value): string
{
    return htmlspecialchars(strip_tags(trim($value)), ENT_QUOTES, 'UTF-8');
}

function validateRequired(array $data, array $fields): array
{
    $missing = [];
    foreach ($fields as $field) {
        if (!isset($data[$field]) || (is_string($data[$field]) && trim($data[$field]) === '')) {
            $missing[] = $field;
        }
    }
    return $missing;
}

function fill($args)
{
    if ($args === 0) {
        $answer = false;
    } elseif ($args === 0.0) {
        $answer = false;
    } elseif ($args === '0') {
        $answer = false;
    } elseif ($args === '') {
        $answer = true;
    } else {
        $answer = empty($args);
    }
    return !$answer;
}