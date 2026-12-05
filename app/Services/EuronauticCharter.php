<?php

namespace App\Services;

use App\Jobs\TranslateEuronauticCharter;
use App\Models\Brand;
use App\Models\CharterLocation;
use App\Models\CharterYacht;
use App\Models\EuronauticYacht;
use App\Models\Language;
use App\Models\SyncSite;
use App\Models\YachtModel;
use App\Settings\ApiSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class EuronauticCharter
{
    public const PROVIDER = 'euronautic';
    public const PILOT_HOST = 'atal.at';
    public const TRANSLATION_QUEUE = 'euronautic-translations';
    private const API = 'https://euronautic.eu/api/v1/';

    public static function allowsSite(CharterYacht $yacht, SyncSite $site): bool
    {
        if ($yacht instanceof EuronauticYacht) {
            return self::isPilot($site);
        }

        return self::isAventura($site);
    }

    public static function isAventura(SyncSite $site): bool
    {
        return in_array(parse_url($site->url, PHP_URL_HOST), [
            'aventuraboats.eu', 'www.aventuraboats.eu', 'aventuraboats.sk', 'www.aventuraboats.sk',
        ], true);
    }

    public static function isPilot(SyncSite $site): bool
    {
        return parse_url($site->url, PHP_URL_SCHEME) === 'https'
            && parse_url($site->url, PHP_URL_HOST) === self::PILOT_HOST;
    }

    public static function credentialsPath(): string
    {
        return (string) env('ATAL_EURONAUTIC_CREDENTIALS', '');
    }

    public function sync(string $part): int
    {
        return Cache::lock('euronautic:'.$part, 1200)->block(3, function () use ($part): int {
            $site = SyncSite::active()->where('sync_euronautic_yachts', true)->get()->first(self::isPilot(...));
            if (!$site) {
                throw new RuntimeException('No active charter sync site matches the Atal.at pilot.');
            }

            return $part === 'catalog' ? $this->catalog($site) : $this->availability($site);
        });
    }

    private function fetch(string $endpoint): array
    {
        $path = self::credentialsPath();
        $credentials = $path !== '' && is_readable($path) ? json_decode(File::get($path), true) : null;
        if (empty($credentials['username']) || empty($credentials['password'])) {
            throw new RuntimeException('Euronautic credentials are missing or invalid.');
        }

        $response = Http::acceptJson()
            ->withBasicAuth($credentials['username'], $credentials['password'])
            ->withoutRedirecting()->connectTimeout(10)->timeout(45)
            ->retry([1000, 3000], throw: false)
            ->get(self::API.$endpoint.'/');
        if (!$response->successful()) {
            throw new RuntimeException('Euronautic '.$endpoint.' HTTP '.$response->status().'.');
        }

        $document = $response->json();
        if (($document['schema_version'] ?? null) !== '1.0'
            || !is_array($document['data'] ?? null) || !array_is_list($document['data'])
            || !array_key_exists('next_cursor', $document) || $document['next_cursor'] !== null) {
            throw new RuntimeException('Euronautic returned an invalid or incomplete '.$endpoint.' snapshot.');
        }

        return $document;
    }

    private function catalog(SyncSite $site): int
    {
        $records = $this->fetch('vessels')['data'];
        if (!$records) {
            throw new RuntimeException('Empty Euronautic catalog requires review.');
        }
        $vessels = [];
        foreach ($records as $record) {
            $id = (string) ($record['id'] ?? '');
            if (!ctype_digit($id) || isset($vessels[$id]) || !in_array($record['status'] ?? null, ['active', 'inactive'], true)
                || !is_string($record['name'] ?? null) || trim($record['name']) === ''
                || !is_string($record['model'] ?? null) || trim($record['model']) === '') {
                throw new RuntimeException('Invalid or duplicate vessel in Euronautic catalog.');
            }
            $vessels[$id] = $record;
        }

        $languages = Language::pluck('code')->all();
        $published = DB::transaction(function () use ($vessels): array {
            $existing = EuronauticYacht::lockForUpdate()->get()
                ->keyBy(fn (EuronauticYacht $yacht) => $yacht->custom_fields['euronautic_vessel_id']);
            $brand = Brand::firstOrCreate(['slug' => 'greenline'], ['name' => 'Greenline']);
            $published = [];
            foreach ($vessels as $id => $record) {
                if ($record['status'] === 'active') {
                    $published[] = $this->saveVessel((string) $id, $record, $brand, $existing->get($id));
                }
            }
            foreach ($existing as $id => $yacht) {
                if (($vessels[$id]['status'] ?? null) !== 'active' && $yacht->state !== 'disabled') {
                    $yacht->state = 'disabled';
                    $yacht->saveQuietly();
                }
            }

            return $published;
        });

        $sync = app(QueuedWordPressSyncService::class);
        foreach (EuronauticYacht::where('state', 'disabled')->get() as $yacht) {
            $sync->queueModelForSite($yacht, $site);
        }
        foreach ($published as $yacht) {
            $fields = $yacht->custom_fields;
            foreach (array_diff($languages, ['en']) as $language) {
                if (self::missingTranslation($fields, $language)) {
                    TranslateEuronauticCharter::dispatch($yacht->id, $language)->onQueue(self::TRANSLATION_QUEUE);
                }
            }
            $this->publishCatalogRecord($yacht, $site);
        }

        return count($published);
    }

    private function saveVessel(string $id, array $record, Brand $brand, ?EuronauticYacht $yacht): EuronauticYacht
    {
        $yacht ??= new EuronauticYacht(['type' => 'euronautic']);
        $model = YachtModel::firstOrCreate(
            ['brand_id' => $brand->id, 'slug' => Str::slug($record['model'])],
            ['name' => $record['model']],
        );
        $location = trim((string) data_get($record, 'base.name', ''));
        $locationId = $location === '' ? null : CharterLocation::firstOrCreate(
            ['slug' => Str::slug($location)], ['name' => $location],
        )->id;
        $name = self::plainText($record['model']).' – '.self::plainText($record['name']);
        $spec = $record['specifications'] ?? [];
        $media = collect($record['media'] ?? [])->filter(
            fn ($image) => self::providerUrl($image['url'] ?? null)
        )->sortBy('position');

        $fields = $yacht->custom_fields ?? [];
        foreach (['description' => 'descriptions', 'short_description' => 'short_descriptions'] as $field => $input) {
            $provided = collect($record[$input] ?? [])->map(fn ($text) => self::plainText($text))
                ->filter(fn ($text) => $text !== '')->all();
            $previous = (array) ($fields[$field] ?? []);
            $unchanged = ($previous['en'] ?? null) === ($provided['en'] ?? null);
            $fields[$field] = array_replace($unchanged ? $previous : [], $provided);
        }

        $yacht->fill([
            'name' => ['en' => $name],
            'slug' => $yacht->slug ?: Str::slug($name).'-euronautic-'.$id,
            'brand_id' => $brand->id,
            'yacht_model_id' => $model->id,
            'state' => 'published',
            'custom_fields' => array_replace($fields, [
                'source' => self::PROVIDER,
                'euronautic_vessel_id' => $id,
                'euronautic_cover_url' => $media->firstWhere('role', 'cover')['url'] ?? '',
                'euronautic_gallery_urls' => $media->whereIn('role', ['gallery', 'interior', 'exterior'])->pluck('url')->values()->all(),
                'euronautic_layout_urls' => $media->where('role', 'layout')->pluck('url')->values()->all(),
                'year' => $record['year_built'] ?? null,
                'lenght' => $spec['length_m'] ?? null,
                'guests_number' => $spec['max_guests'] ?? null,
                'Cabins' => $spec['cabins'] ?? null,
                'Bathrooms' => $spec['bathrooms'] ?? null,
                'engine' => isset($spec['engine_count'], $spec['engine_power_hp_each'])
                    ? $spec['engine_count'].' × '.$spec['engine_power_hp_each'].' HP' : null,
            ]),
        ]);
        $yacht->charter_location_id = $locationId;
        if (!$yacht->exists || $yacht->isDirty()) {
            $yacht->synchronizeNameTranslations();
            $yacht->saveQuietly();
        }

        return $yacht;
    }

    public static function missingTranslation(array $fields, string $locale): bool
    {
        foreach (['description', 'short_description'] as $key) {
            if (!empty($fields[$key]['en']) && empty($fields[$key][$locale])) {
                return true;
            }
        }

        return false;
    }

    public function publishCatalogRecord(EuronauticYacht $yacht, ?SyncSite $site = null): void
    {
        $site ??= SyncSite::active()->where('sync_euronautic_yachts', true)->get()->first(self::isPilot(...));
        if (!$site || $yacht->state !== 'published') {
            return;
        }
        foreach (array_unique([$site->default_language, ...($site->supported_languages ?? [])]) as $locale) {
            if ($locale && self::missingTranslation($yacht->custom_fields, $locale)) {
                return;
            }
        }

        app(QueuedWordPressSyncService::class)->queueModelForSite($yacht, $site, skipSynced: true);
    }

    private function availability(SyncSite $site): int
    {
        $document = $this->fetch('availability');
        if (($document['currency'] ?? null) !== 'EUR'
            || ($document['query'] ?? null) != ['from' => null, 'to' => null, 'nights' => null]
            || !is_string($document['checked_at'] ?? null) || strtotime($document['checked_at']) === false) {
            throw new RuntimeException('Euronautic did not return a complete EUR availability snapshot.');
        }

        $catalog = EuronauticYacht::where('state', 'published')
            ->get()->keyBy(fn (EuronauticYacht $yacht) => $yacht->custom_fields['euronautic_vessel_id']);
        if ($catalog->isEmpty()) {
            throw new RuntimeException('Import the Euronautic catalog before the availability snapshot.');
        }
        $byVessel = [];
        $seen = [];
        foreach ($document['data'] as $offer) {
            $vessel = (string) ($offer['vessel_id'] ?? '');
            $id = (string) ($offer['offer_id'] ?? '');
            $start = $offer['check_in'] ?? '';
            $end = $offer['check_out'] ?? '';
            if (!ctype_digit($vessel) || $id === '' || isset($seen[$id]) || !self::date($start) || !self::date($end)
                || $end <= $start || !self::providerUrl(data_get($offer, 'booking.url'))
                || !is_int(data_get($offer, 'price.rental_minor')) || data_get($offer, 'price.rental_minor') < 0
                || !is_int(data_get($offer, 'price.total_minor')) || data_get($offer, 'price.total_minor') < 0) {
                throw new RuntimeException('Invalid or duplicate offer in Euronautic availability snapshot.');
            }
            $seen[$id] = true;
            if ($catalog->has($vessel)) {
                $byVessel[$vessel][] = $offer;
            }
        }
        $snapshot = ['checked_at' => $document['checked_at'], 'currency' => 'EUR', 'vessels' => (object) $byVessel];
        File::replace(storage_path('app/private/euronautic-availability.json'), json_encode($snapshot, JSON_THROW_ON_ERROR), 0600);
        $today = now('Europe/Zagreb')->toDateString();
        foreach ($catalog as $id => $yacht) {
            $weekly = [];
            foreach ($byVessel[$id] ?? [] as $offer) {
                if ($offer['check_in'] >= $today
                    && strtotime($offer['check_out'].' UTC') - strtotime($offer['check_in'].' UTC') === 7 * 86400) {
                    $weekly[] = $offer['price']['rental_minor'];
                }
            }
            DB::transaction(function () use ($yacht, $weekly): void {
                $current = EuronauticYacht::lockForUpdate()->find($yacht->id);
                if (!$current || $current->state !== 'published') {
                    return;
                }
                $fields = $current->custom_fields;
                $fields['low_season_price'] = $weekly ? min($weekly) / 100 : null;
                $fields['high_season_price'] = $weekly ? max($weekly) / 100 : null;
                $current->price = $fields['low_season_price'];
                $current->custom_fields = $fields;
                if ($current->isDirty()) {
                    $current->saveQuietly();
                }
            });
        }

        $apiKey = $site->api_key ?: app(ApiSettings::class)->sync_api_key;
        $response = Http::acceptJson()->withHeaders(['X-API-Key' => $apiKey])
            ->withoutRedirecting()->connectTimeout(10)->timeout(45)->retry([1000, 3000], throw: false)
            ->post('https://'.self::PILOT_HOST.'/wp-json/atal-sync/v2/euronautic-availability', $snapshot);
        if (!$response->successful() || $response->json('success') !== true) {
            throw new RuntimeException('Atal.at did not accept the Euronautic snapshot (HTTP '.$response->status().').');
        }

        return array_sum(array_map('count', $byVessel));
    }

    public static function plainText(mixed $value): string
    {
        return is_string($value) ? trim(strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) : '';
    }

    private static function date(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private static function providerUrl(mixed $url): bool
    {
        return is_string($url) && parse_url($url, PHP_URL_SCHEME) === 'https'
            && parse_url($url, PHP_URL_HOST) === 'euronautic.eu' && parse_url($url, PHP_URL_USER) === null;
    }
}
