<?php

namespace App\Jobs;

use App\Models\EuronauticYacht;
use App\Models\Language;
use App\Services\EuronauticCharter;
use App\Services\TranslationService;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class TranslateEuronauticCharter implements ShouldQueue, ShouldBeUnique
{
    use Queueable;

    public int $tries = 3;
    public int $timeout = 75;
    public int $uniqueFor = 3600;
    public array $backoff = [60, 300];

    public function __construct(public int $yachtId, public string $locale) {}

    public function uniqueId(): string
    {
        return $this->yachtId.':'.$this->locale;
    }

    public function handle(TranslationService $translator, EuronauticCharter $euronautic): void
    {
        $yacht = EuronauticYacht::find($this->yachtId);
        if (!$yacht || $yacht->state !== 'published') {
            return;
        }
        $source = [];
        foreach (['description', 'short_description'] as $field) {
            $values = $yacht->custom_fields[$field] ?? [];
            if (!empty($values['en']) && empty($values[$this->locale])) {
                $source[$field] = $values['en'];
            }
        }
        if (!$source) {
            return;
        }
        $translated = $translator->translateStructured($source, $this->locale, 'en');
        foreach (array_keys($source) as $field) {
            $translated[$field] = EuronauticCharter::plainText($translated[$field] ?? null);
            if ($translated[$field] === '' || $translated[$field] === $source[$field]) {
                throw new RuntimeException('Euronautic charter description translation is missing.');
            }
        }

        $updated = DB::transaction(function () use ($source, $translated): ?EuronauticYacht {
            $current = EuronauticYacht::lockForUpdate()->find($this->yachtId);
            if (!$current || $current->state !== 'published') {
                return null;
            }
            $fields = $current->custom_fields;
            foreach ($source as $field => $text) {
                if (($fields[$field]['en'] ?? null) !== $text) {
                    return null;
                }
                $fields[$field][$this->locale] ??= $translated[$field];
            }
            $current->custom_fields = $fields;
            $current->translation_status = !Language::pluck('code')->contains(
                fn ($locale) => EuronauticCharter::missingTranslation($fields, $locale)
            );
            $current->saveQuietly();

            return $current;
        });

        if ($updated) {
            $euronautic->publishCatalogRecord($updated);
        }
    }
}
