<?php

declare(strict_types=1);

namespace App\Modules\Assistant\Services;

/**
 * BAFO's help knowledge (resources/assistant/knowledge.{ar,en}.md): pages, how-to guides, rules
 * and troubleshooting for the features of the production release scope. It is the only source of
 * product facts the assistant may state.
 */
final class KnowledgeBase
{
    /**
     * @var array<string, string>
     */
    private array $loaded = [];

    public function for(string $locale): string
    {
        $locale = $locale === 'en' ? 'en' : 'ar';

        if (! isset($this->loaded[$locale])) {
            $path = resource_path("assistant/knowledge.{$locale}.md");
            $this->loaded[$locale] = is_file($path) ? trim((string) file_get_contents($path)) : '';
        }

        return $this->loaded[$locale];
    }
}
