<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ApplicationController
{
    private const CONTACT_OR_LINE_BREAK = '~[\p{C}\p{Zl}\p{Zp}@＠]|://|www\.|[\p{L}\d]\.(?:[a-z]{2,}|рф|рус|москва)\b~iu';

    public function send(Request $request)
    {
        try {
            // В этих полях ожидаем короткое описание без ссылок и контактов.
            $plainText = [
                'regex:/\p{L}/u',
                'not_regex:'.self::CONTACT_OR_LINE_BREAK,
            ];

            $data = $request->validate([
                'name' => ['bail', 'required', 'string', 'max:80', ...$plainText],
                'phone' => ['bail', 'required', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]+$/D'],
                'context_type' => ['nullable', 'in:service,partner,general'],
                'context_id' => ['nullable', 'integer'],
                'context_title' => ['nullable', 'string', 'max:255'],
                'context_url' => ['nullable', 'string', 'max:2048'],
                'referrer' => ['nullable', 'string', 'max:2048'],
                'utm_source' => ['nullable', 'string', 'max:255'],
                'utm_medium' => ['nullable', 'string', 'max:255'],
                'utm_campaign' => ['nullable', 'string', 'max:255'],
                'utm_content' => ['nullable', 'string', 'max:255'],
                'utm_term' => ['nullable', 'string', 'max:255'],
                'website' => ['nullable', 'string', 'max:255'],
                'hp_time' => ['nullable', 'string', 'max:32'],
                'activity_type' => ['bail', 'nullable', 'string', 'max:120', ...$plainText],
            ], [
                'name.*' => 'Укажите имя без ссылок и контактов, до 80 символов.',
                'phone.*' => 'Введите корректный номер телефона.',
                'activity_type.*' => 'Укажите вид деятельности без ссылок и контактов, до 120 символов.',
                '*.*' => 'Проверьте данные формы и попробуйте снова.',
            ]);

            // 1) honeypot: если поле заполнено — бот
            if (!empty($data['website'])) {
                // делаем вид, что всё ок (чтобы боты не учились)
                return response()->json([
                    'success' => true,
                    'msg' => 'Данные успешно отправлены, наш менеджер свяжется с вами в ближайшее время!'
                ]);
            }

            // 2) слишком быстрая отправка (менее 2 секунд) — почти всегда бот
            $hpTime = (int)($data['hp_time'] ?? 0);
            if ($hpTime > 0) {
                $elapsedMs = (int)(microtime(true) * 1000) - $hpTime;

                if ($elapsedMs < 2000) {
                    return response()->json([
                        'success' => true,
                        'msg' => 'Данные успешно отправлены, наш менеджер свяжется с вами в ближайшее время!'
                    ]);
                }
            }

            $phoneNormalized = $this->normalizePhone($data['phone']);
            if ($phoneNormalized === null) {
                throw ValidationException::withMessages(['phone' => 'Введите корректный номер телефона.']);
            }

            // Посетитель не редактирует эти поля. Пропускаем подозрительные метки, сохраняя заявку.
            foreach (['context_title', 'utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $field) {
                if (preg_match(self::CONTACT_OR_LINE_BREAK, $data[$field] ?? '')) {
                    unset($data[$field]);
                }
            }
            foreach (['context_url', 'referrer'] as $field) {
                if (! Str::isUrl($data[$field] ?? '', ['http', 'https'])) {
                    unset($data[$field]);
                }
            }

            $type = $data['context_type'] ?? 'general';
            $typeLabel = match ($type) {
                'service' => 'Услуга',
                'partner' => 'Партнёр',
                default => 'Общее',
            };

            $title = $data['context_title'] ?? null;
            $url = $data['context_url'] ?? null;
            $activityType = $data['activity_type'] ?? null;

            $createdAt = now()->timezone('Europe/Moscow')->format('d.m.Y H:i');

            // Красивое HTML-сообщение для Telegram
            $lines = [];
            if (!empty($activityType)) {
                $lines[] = "📩 <b>Новая заявка \"Стать партнером\"</b>";
            } else {
                $lines[] = "📩 <b>Новая заявка</b>";
            }

            $lines[] = "🕒 <b>Время:</b> {$createdAt}";
            $lines[] = "";
            $lines[] = "👤 <b>Имя:</b> " . e($data['name']);
            $lines[] = "📞 <b>Телефон:</b> <code>" . e($phoneNormalized) . "</code>";
            if (!empty($activityType)) {
                $lines[] = "🛠️ <b>Вид деятельности:</b> <code>" . e($activityType) . "</code>";
            }

            $lines[] = "";
            $lines[] = "📌 <b>Источник:</b> {$typeLabel}";

            $hasUtm = !empty($data['utm_source']) || !empty($data['utm_medium']) || !empty($data['utm_campaign'])
                || !empty($data['utm_content']) || !empty($data['utm_term']);

            if ($hasUtm || !empty($data['referrer'])) {
                $lines[] = "";
                $lines[] = "📣 <b>Маркетинг</b>";

                if (!empty($data['referrer'])) {
                    $lines[] = "↩️ <b>Referrer:</b> " . e($data['referrer']);
                }

                $utmParts = [];
                foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'] as $k) {
                    if (!empty($data[$k])) {
                        $utmParts[] = strtoupper(str_replace('utm_', '', $k)) . '=' . $data[$k];
                    }
                }
                if (!empty($utmParts)) {
                    $lines[] = "🏷️ <b>UTM:</b> " . e(implode(' | ', $utmParts));
                }
            }

            if ($title) {
                $lines[] = "🧩 <b>Что интересует:</b> " . e($title);
            }

            if ($url && parse_url($url, PHP_URL_HOST) === $request->getHost()) {
                // Telegram понимает HTML-ссылки
                $safeUrl = e($url);
                $lines[] = "🔗 <b>Страница:</b> <a href=\"{$safeUrl}\">открыть</a>";
            }

            // Можно добавить тех. инфу (не обязательно)
            $lines[] = "";
            $lines[] = "🧾 <b>ID:</b> <code>" . Str::uuid() . "</code>";

            $msg = implode("\n", $lines);

            $token = config('services.telegram.bot_token');
            $chatId = config('services.telegram.chat_id');

            if (!$token || !$chatId) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Сервис уведомлений не настроен.',
                ], 500);
            }

            // Учитываем и параллельные отправки, пока Telegram отвечает.
            $phoneKey = 'application:phone:'.hash('sha256', $phoneNormalized);
            if (RateLimiter::hit($phoneKey, 600) > 3) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Для этого номера уже оставлено несколько заявок. Попробуйте через 10 минут.',
                ], 429);
            }

            try {
                $resp = Http::asForm()
                    ->timeout(10)
                    ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                        'chat_id' => $chatId,
                        'text' => $msg,
                        'parse_mode' => 'HTML',
                        'disable_web_page_preview' => true,
                    ]);
            } finally {
                if (! isset($resp) || ! $resp->successful()) {
                    RateLimiter::decrement($phoneKey, 600);
                }
            }

            if (!$resp->successful()) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Не удалось отправить заявку. Попробуйте позже.',
                ], 500);
            }

            return response()->json([
                'success' => true,
                'msg' => 'Данные успешно отправлены, наш менеджер свяжется с вами в ближайшее время!',
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'msg' => $e->validator->errors()->first(),
            ], 422);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'msg' => 'Внутренняя ошибка, попробуй отправить данные позже!',
            ], 500);
        }
    }

    private function normalizePhone(string $raw): ?string
    {
        $digits = preg_replace('/\D+/', '', $raw);
        if (! preg_match('/^(?:[78][0-9]{10}|9[0-9]{9})$/', $digits)) {
            return null;
        }

        $number = substr($digits, -10);

        return preg_match('/^([0-9])\1{9}$/', $number) ? null : '+7'.$number;
    }
}
