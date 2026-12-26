<?php

namespace App\Support;

/** Checks a USSD script's steps and issue rules (action form + Library). Null = fine, else the message. */
class UssdScriptCheck
{
    /** Steps: a list of { action: dial|reply|wait|offers, value?, expect? (regex), final? }. */
    public static function stepsError(mixed $steps): ?string
    {
        if (! is_array($steps) || ! array_is_list($steps)) {
            return 'Steps must be a JSON list: [ { "action": "dial", … }, … ]';
        }

        foreach ($steps as $i => $step) {
            $n = $i + 1;
            if (! is_array($step) || ! in_array($step['action'] ?? null, \App\Models\ServiceAction::STEP_ACTIONS, true)) {
                return "Step {$n}: \"action\" must be one of " . implode(', ', \App\Models\ServiceAction::STEP_ACTIONS) . '.';
            }
            if (in_array($step['action'], ['dial', 'reply'], true) && ! isset($step['value'])) {
                return "Step {$n}: \"{$step['action']}\" needs a \"value\".";
            }
            if ($step['action'] === 'offers') {
                if ($i === 0 || in_array('offers', array_column(array_slice($steps, 0, $i), 'action'), true)) {
                    return "Step {$n}: one offer list, after the code is dialed.";
                }
                if (! preg_match('/^([*#]|\d{1,2})?$/', trim((string) ($step['value'] ?? '')))) {
                    return "Step {$n}: the next page key is * or # or a number. Empty = as the screen says.";
                }
            }
            if (isset($step['expect']) && ! self::validRegex($step['expect'])) {
                return "Step {$n}: \"expect\" is not a valid regular expression.";
            }
        }

        return null;
    }

    /** Rules: a list of { match (regex), action: reply|reply_option|ask_user|abort|retry|wait, … }. */
    public static function rulesError(mixed $rules): ?string
    {
        if (! is_array($rules) || ! array_is_list($rules)) {
            return 'Rules must be a JSON list: [ { "match": "…", "action": "abort" }, … ]';
        }

        foreach ($rules as $i => $rule) {
            $n = $i + 1;
            if (! is_array($rule) || ! is_string($rule['match'] ?? null) || ! self::validRegex($rule['match'])) {
                return "Rule {$n}: \"match\" must be a valid regular expression.";
            }
            if (! in_array($rule['action'] ?? null, \App\Models\ServiceAction::RULE_ACTIONS, true)) {
                return "Rule {$n}: \"action\" must be one of " . implode(', ', \App\Models\ServiceAction::RULE_ACTIONS) . '.';
            }
        }

        return null;
    }

    /** Patterns are written Java-style for the app ("(?i)pin"); check them the same way. */
    public static function validRegex(mixed $pattern): bool
    {
        if (! is_string($pattern) || $pattern === '') {
            return false;
        }

        return \App\Models\SmsRule::validPattern($pattern);
    }
}
