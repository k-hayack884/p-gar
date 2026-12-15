<?php

use App\Infrastructure\Clients\GeminiAlertDecisionClient;

$readSetting = static function (string $name): ?string {
    $value = env($name);

    return is_string($value) && trim($value) !== '' ? $value : null;
};

return [
    'key' => $readSetting('ORCHID_ALERT_GEMINI_API_KEY') ?? $readSetting('ORCHID_PHOTO_GEMINI_API_KEY'),
    'model' => $readSetting('ORCHID_ALERT_GEMINI_MODEL') ?? $readSetting('ORCHID_PHOTO_GEMINI_MODEL'),
    'prompt_version' => $readSetting('ORCHID_ALERT_GEMINI_PROMPT_VERSION') ?? GeminiAlertDecisionClient::PROMPT_VERSION,
];
