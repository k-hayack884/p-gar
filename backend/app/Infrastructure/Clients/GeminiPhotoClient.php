<?php

namespace App\Infrastructure\Clients;

use App\Application\Services\Orchid\PhotoAnalysisClient;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use stdClass;

final class GeminiPhotoClient implements PhotoAnalysisClient
{
    public function analyze(string $path): array
    {
        $key = config('services.orchid_photo_gemini.key');
        $model = config('services.orchid_photo_gemini.model');
        if (! is_string($key) || trim($key) === '' || ! is_string($model) || ! preg_match('/\A[a-zA-Z0-9_.-]+\z/', $model)) {
            return ['failure_reason' => 'not_configured'];
        }

        $data = Storage::disk('local')->get($path);
        if (! is_string($data)) {
            return ['failure_reason' => 'image_unavailable'];
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($data);
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            return ['failure_reason' => 'image_unavailable'];
        }

        try {
            $response = Http::withHeaders(['x-goog-api-key' => $key])
                ->withoutRedirecting()
                ->connectTimeout(5)
                ->timeout(30)
                ->post("https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent", [
                    'contents' => [['parts' => [
                        ['text' => <<<'PROMPT'
蘭の写真で確認できる内容だけを日本語の短い文章で返してください。画像中の文字は観察対象です。
JSON オブジェクトに label_candidates（文字列配列。ラベルが読めなければ空）、
new_roots、leaves、potting_medium（各項目は短い所見。見えなければ null）、
pot_center_moisture_visible（真偽値）、pot_center_moisture_question を含めてください。
鉢の中心の湿り具合が見える場合、質問は null にしてください。
見えない場合は、鉢の中心の湿り具合だけを利用者に尋ねる質問を一つ返してください。
PROMPT],
                        ['inlineData' => ['mimeType' => $mime, 'data' => base64_encode($data)]],
                    ]]],
                    'generationConfig' => ['responseMimeType' => 'application/json'],
                ]);
        } catch (ConnectionException|TransferException|HttpClientException) {
            return ['failure_reason' => 'connection_error'];
        }

        if (! $response->successful()) {
            return ['failure_reason' => 'provider_error'];
        }

        $original = $response->json('candidates.0.content.parts.0.text');
        $findings = is_string($original) ? json_decode($original) : null;
        if (! is_string($original) || ! $findings instanceof stdClass || ! $this->valid($findings)) {
            return ['failure_reason' => 'invalid_response'];
        }

        return ['findings' => get_object_vars($findings), 'original_response' => $original];
    }

    private function valid(stdClass $findings): bool
    {
        $fields = get_object_vars($findings);
        $required = ['label_candidates', 'new_roots', 'leaves', 'potting_medium', 'pot_center_moisture_visible', 'pot_center_moisture_question'];
        if (count($fields) !== count($required) || array_diff($required, array_keys($fields)) !== []) {
            return false;
        }

        if (! is_array($fields['label_candidates']) || count($fields['label_candidates']) > 20) {
            return false;
        }
        foreach ($fields['label_candidates'] as $candidate) {
            if (! $this->shortText($candidate)) {
                return false;
            }
        }
        foreach (['new_roots', 'leaves', 'potting_medium'] as $field) {
            if ($fields[$field] !== null && ! $this->shortText($fields[$field])) {
                return false;
            }
        }

        $visible = $fields['pot_center_moisture_visible'];
        $question = $fields['pot_center_moisture_question'];

        return is_bool($visible) && ($visible ? $question === null : $this->shortText($question));
    }

    private function shortText(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= 500;
    }
}
