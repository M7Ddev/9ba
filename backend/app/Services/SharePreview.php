<?php

namespace App\Services;

use App\Models\Brew;

/**
 * The text a messaging app shows when someone pastes a recipe link.
 *
 * WhatsApp, Telegram, iMessage and the rest fetch the URL and read Open Graph
 * tags from the raw HTML — they never run JavaScript, so the React app cannot
 * set these. The server has to, which is why this exists at all.
 *
 * Labels are duplicated from the frontend's translations on purpose: the two
 * strings that matter here are few, and pulling the JS file into PHP would be
 * far more machinery than it saves.
 */
class SharePreview
{
    private const LABELS = [
        'ar' => [
            'site' => 'صَبّة',
            'tagline' => 'مساعدك لتحضير قهوة مختصة بوصفات دقيقة',
            'suffix' => 'وصفة من صَبّة',
            'coffee' => 'قهوة',
            'water' => 'ماء',
            'ice' => 'ثلج',
            'g' => 'جم',
            'ml' => 'مل',
            'deg' => '°م',
            'methods' => [
                'French Press' => 'فرنش برس', 'Espresso' => 'إسبريسو',
                'Moka Pot' => 'موكا بوت', 'AeroPress' => 'إيروبريس',
            ],
            'origins' => [
                'Colombia' => 'كولومبيا', 'Ethiopia' => 'إثيوبيا', 'Yemen' => 'اليمن',
                'Brazil' => 'البرازيل', 'Kenya' => 'كينيا',
            ],
        ],
        'en' => [
            'site' => 'Sabba',
            'tagline' => 'Your assistant for precise specialty coffee recipes',
            'suffix' => 'a Sabba recipe',
            'coffee' => 'coffee',
            'water' => 'water',
            'ice' => 'ice',
            'g' => 'g',
            'ml' => 'ml',
            'deg' => '°C',
            'methods' => [],
            'origins' => [],
        ],
    ];

    /**
     * Tags for the app itself, used on every page that is not a recipe link.
     *
     * @return array{title: string, description: string}
     */
    public function forSite(): array
    {
        $labels = self::LABELS['ar'];

        return ['title' => $labels['site'], 'description' => $labels['tagline']];
    }

    /**
     * Tags for a shared recipe, in the language it was written in:
     *   title        "قهوة محمد ☕ — وصفة من صَبّة"
     *   description  "18.2 جم قهوة · 300 مل ماء · 93°م — V60 · xBloom · إثيوبيا"
     *
     * @return array{title: string, description: string}
     */
    public function forBrew(Brew $brew): array
    {
        $labels = self::LABELS[$brew->language] ?? self::LABELS['ar'];
        $recipe = $brew->recipe;
        $setup = $brew->setup ?? [];

        // Iced: water_ml is the total and already includes the ice, so the
        // preview names the hot water actually poured — "180 ml water · 120 g
        // ice", not "300 ml water · 120 g ice", which reads as 420 in all.
        $iced = ($recipe['ice_grams'] ?? 0) > 0;
        $water = $iced ? ($recipe['brew_water_ml'] ?? null) : ($recipe['water_ml'] ?? null);

        $numbers = array_filter([
            $this->amount($recipe['coffee_grams'] ?? null, $labels['g'], $labels['coffee']),
            $this->amount($water, $labels['ml'], $labels['water']),
            $iced ? $this->amount($recipe['ice_grams'], $labels['g'], $labels['ice']) : null,
            isset($recipe['water_temp_c']) ? $this->number($recipe['water_temp_c']).$labels['deg'] : null,
        ]);

        $grinder = $setup['grinder'] ?? $brew->grinder;

        $kit = array_filter([
            $labels['methods'][$brew->method] ?? $brew->method,
            $grinder !== null && $grinder !== 'Other' ? $grinder : null,
            $labels['origins'][$brew->origin] ?? ($brew->origin !== 'Other' ? $brew->origin : null),
        ]);

        $description = implode(' · ', $numbers);
        if ($kit !== []) {
            $description .= ($description === '' ? '' : ' — ').implode(' · ', $kit);
        }

        return [
            'title' => ($brew->recipe_name ?? $labels['site']).' — '.$labels['suffix'],
            'description' => $description !== '' ? $description : $labels['tagline'],
        ];
    }

    private function amount(mixed $value, string $unit, string $what): ?string
    {
        return is_numeric($value) ? "{$this->number($value)} {$unit} {$what}" : null;
    }

    /** 18.0 -> "18", 18.25 -> "18.3": what a person would write. */
    private function number(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 1, '.', ''), '0'), '.');
    }
}
