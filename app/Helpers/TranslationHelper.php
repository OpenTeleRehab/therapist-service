<?php

namespace App\Helpers;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;

class TranslationHelper
{
    /**
     * @param integer $language_id
     *
     * @return array
     */
    public static function getTranslations($language_id = '', $plaform = 'therapist_portal')
    {
        return self::fetch(Auth::user()?->language_id ?? $language_id, $plaform);
    }

    /**
     * Translations in the language of whoever receives the text, e.g. a push. Unlike getTranslations, the signed-in
     * user (who sends it) doesn't override that language; theirs is used only when the recipient has none.
     *
     * @param integer|null $languageId
     * @param string $platform
     *
     * @return array
     */
    public static function getRecipientTranslations($languageId, $platform = 'therapist_portal')
    {
        return self::fetch($languageId ?: Auth::user()?->language_id, $platform);
    }

    /**
     * @param integer|null $languageId
     * @param string $platform
     *
     * @return array
     */
    private static function fetch($languageId, $platform)
    {
        $translations = [];
        $requestTranslation = Http::get(env('ADMIN_SERVICE_URL') . '/translation/i18n/' . $platform, [
            'lang' => $languageId
        ]);

        if (!empty($requestTranslation) && $requestTranslation->successful()) {
            $translationData = $requestTranslation->json()['data'];
            foreach ($translationData as $translation) {
                $translations[$translation['key']] = $translation['value'];
            }
        }

        return $translations;
    }
}
