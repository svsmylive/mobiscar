<?php

namespace App\Http\Controllers;

use App\Support\ApplicationToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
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
                'consent' => ['accepted'],
                'activity_type' => ['bail', 'nullable', 'string', 'max:120', ...$plainText],
            ], [
                'name.*' => 'Укажите имя без ссылок и контактов, до 80 символов.',
                'consent.*' => 'Подтвердите согласие с политикой конфиденциальности.',
                'phone.*' => 'Введите корректный номер телефона.',
                'activity_type.*' => 'Укажите вид деятельности без ссылок и контактов, до 120 символов.',
                '*.*' => 'Проверьте данные формы и попробуйте снова.',
            ]);

            if (isset($data['website'])) {
                return $this->accepted();
            }

            $phoneNormalized = $this->normalizePhone($data['phone']);
            if ($phoneNormalized === null) {
                throw ValidationException::withMessages(['phone' => 'Введите корректный номер телефона.']);
            }

            if (! ApplicationToken::consume($request->header('X-Application-Token'))) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Страница устарела. Обновите её и попробуйте снова.',
                ], 419);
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

            $phoneKey = 'application:phone:'.hash('sha256', $phoneNormalized);
            // Смена имени, страницы или UTM не делает общую заявку новой.
            $purpose = match (true) {
                ! empty($activityType) => 'join',
                $type === 'general' => 'general',
                default => $type.':'.(int) ($data['context_id'] ?? 0),
            };

            // Пока Telegram отвечает, параллельный запрос не должен уйти второй раз.
            $lock = Cache::lock($phoneKey.':sending', 30);
            if (! $lock->get()) {
                return response()->json([
                    'success' => false,
                    'msg' => 'Заявка уже отправляется. Дождитесь ответа.',
                ], 429);
            }

            try {
                return $this->deliver($phoneKey, $purpose, $token, $chatId, $msg);
            } finally {
                $lock->release();
            }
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

    private function deliver(string $phoneKey, string $purpose, string $token, string $chatId, string $msg): JsonResponse
    {
        $sentKey = $phoneKey.':sent:'.$purpose;
        if (Cache::has($sentKey)) {
            return $this->accepted();
        }

        if (RateLimiter::tooManyAttempts($phoneKey, 3)) {
            return response()->json([
                'success' => false,
                'msg' => 'Для этого номера уже оставлено несколько заявок. Попробуйте через 10 минут.',
            ], 429);
        }

        $resp = Http::asForm()
            ->timeout(10)
            ->post("https://api.telegram.org/bot{$token}/sendMessage", [
                'chat_id' => $chatId,
                'text' => $msg,
                'parse_mode' => 'HTML',
                'disable_web_page_preview' => true,
            ]);

        if (! $resp->successful() || $resp->json('ok') !== true) {
            return response()->json([
                'success' => false,
                'msg' => 'Не удалось отправить заявку. Попробуйте позже.',
            ], 500);
        }

        Cache::put($sentKey, true, now()->addDay());
        RateLimiter::hit($phoneKey, 600);

        return $this->accepted();
    }

    private function accepted(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'msg' => 'Данные успешно отправлены, наш менеджер свяжется с вами в ближайшее время!',
        ]);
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
