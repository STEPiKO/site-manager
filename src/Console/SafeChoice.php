<?php

declare(strict_types=1);

namespace SiteManager\Console;

use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Style\SymfonyStyle;

final class SafeChoice
{
    /** @param list<string> $choices */
    public static function ask(SymfonyStyle $io, string $prompt, array $choices, string|int|null $default = null): string
    {
        if (is_string($default)) {
            $index = array_search($default, $choices, true);
            $default = $index !== false ? $index : $default;
        }
        $question = new ChoiceQuestion($prompt, $choices, $default);
        $question->setErrorMessage('Invalid choice. Select a listed index or value.');
        // Не используем редактор autocomplete, который повторно выводит введённые байты.
        $question->setAutocompleterValues(null);
        return $io->askQuestion($question);
    }
}
