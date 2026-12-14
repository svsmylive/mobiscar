<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApplicationTest extends TestCase
{
    private const CONTACT = ['name' => 'Анна-Мария', 'phone' => '+7 (918) 123-45-67', 'consent' => '1'];

    private ResponseSequence $telegram;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.telegram.bot_token' => 'test', 'services.telegram.chat_id' => 'test']);
        Http::preventStrayRequests();
        $this->telegram = Http::fakeSequence('https://api.telegram.org/*')->whenEmpty(Http::response(['ok' => true]));
    }

    private function prepareForm(): array
    {
        $tokens = $this->getJson('/csrf-token')->assertOk()->json();
        $this->travel($tokens['delay_ms'])->milliseconds();

        return ['X-Application-Token' => $tokens['application_token']];
    }

    private function submit(array $data, array $headers = []): TestResponse
    {
        return $this->postJson('/application', $data, $this->prepareForm() + $headers);
    }

    public static function invalidApplications(): array
    {
        return [
            'partner advertisement' => [[
                'context_type' => 'partner',
                'name' => 'QA Lab',
                'phone' => '+79999999999',
                'activity_type' => 'Предлагаю добавить проверку номера прямо в форму на сайте. '
                    .'Посетитель подтверждает номер кодом перед отправкой заявки. Напишите мне в Telegram: @example',
            ]],
            'short Telegram handle' => [['activity_type' => 'Пишите @example']],
            'messenger link' => [['activity_type' => 'Связь t.me/example']],
            'site' => [['activity_type' => 'Запчасти example.ru']],
            'link in name' => [['name' => 'https://example.org']],
            'handle in name' => [['name' => '@example']],
            'multiple lines' => [['activity_type' => "Автосервис\nПредложение"]],
            'long activity' => [['activity_type' => str_repeat('я', 121)]],
            'long name' => [['name' => str_repeat('я', 81)]],
            'placeholder phone' => [['phone' => '+7 (999) 999-99-99']],
            'incomplete phone' => [['phone' => '7918123']],
            'contact in phone' => [['phone' => '79181234567 @example']],
            'no consent' => [['consent' => '0']],
            'wrong field type' => [['name' => ['test']]],
        ];
    }

    #[DataProvider('invalidApplications')]
    public function test_invalid_application_does_not_reach_telegram(array $input): void
    {
        $this->postJson('/application', $input + self::CONTACT)
            ->assertUnprocessable()
            ->assertJson(['success' => false])
            ->assertJsonStructure(['msg']);

        Http::assertNothingSent();
    }

    public function test_partner_can_describe_their_business(): void
    {
        $this->submit(self::CONTACT + [
            'context_type' => 'partner',
            'activity_type' => 'СТО «Юг» — ремонт ДВС, диагностика и шиномонтаж 24/7',
        ])->assertOk()->assertJson(['success' => true]);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://api.telegram.org/bottest/sendMessage'
            && str_contains($request['text'], 'Стать партнером')
            && str_contains($request['text'], 'шиномонтаж 24/7')
            && str_contains($request['text'], '+79181234567'));
    }

    public function test_partner_callback_does_not_require_a_business_description(): void
    {
        $this->submit(self::CONTACT + [
            'context_type' => 'partner',
            'context_title' => 'СТО «Юг»',
            'context_url' => url('/partners'),
            'referrer' => 'https://yandex.ru/',
            'utm_source' => 'search',
        ])->assertOk();

        Http::assertSent(fn (Request $request) => str_contains($request['text'], 'СТО «Юг»')
            && str_contains($request['text'], url('/partners'))
            && str_contains($request['text'], 'SOURCE=search')
            && ! str_contains($request['text'], 'Стать партнером'));
    }

    public function test_honeypot_is_not_forwarded(): void
    {
        $this->submit(self::CONTACT + ['website' => 'bot'])->assertOk();
        Http::assertNothingSent();
    }

    public function test_missing_forged_and_premature_tokens_do_not_reach_telegram(): void
    {
        $token = $this->getJson('/csrf-token')->assertOk()->json('application_token');
        $this->postJson('/application', self::CONTACT + ['hp_time' => '1'])->assertStatus(419);
        $this->postJson('/application', self::CONTACT, ['X-Application-Token' => $token])->assertStatus(419);
        $this->travel(3)->seconds();
        $forged = now()->subMinutes(2)->getTimestampMs().substr($token, 13);
        $this->postJson('/application', self::CONTACT, ['X-Application-Token' => $forged])->assertStatus(419);

        Http::assertNothingSent();
    }

    public function test_expired_tokens_and_tokens_from_another_session_require_refresh(): void
    {
        $expired = $this->prepareForm();
        $this->travel(31)->minutes();
        $this->postJson('/application', self::CONTACT, $expired)->assertStatus(419);

        $otherSession = $this->prepareForm();
        $this->flushSession();
        $this->postJson('/application', self::CONTACT, $otherSession)->assertStatus(419);
        Http::assertNothingSent();

        $this->submit(self::CONTACT)->assertOk();
        Http::assertSentCount(1);
    }

    public function test_token_cannot_be_reused_for_another_phone(): void
    {
        $headers = $this->prepareForm();
        $this->postJson('/application', self::CONTACT, $headers)->assertOk();
        $this->postJson('/application', ['phone' => '79181234568'] + self::CONTACT, $headers)->assertStatus(419);
        Http::assertSentCount(1);
    }

    public function test_suspicious_metadata_is_omitted_without_losing_the_contact(): void
    {
        $this->submit(self::CONTACT + [
            'context_title' => 'Напишите @example',
            'context_url' => 'https://example.org/',
            'utm_content' => 't.me/example',
            'referrer' => 'Пишите @example',
            'utm_source' => 'search',
        ])->assertOk();

        Http::assertSent(fn (Request $request) => ! str_contains($request['text'], 'example')
            && str_contains($request['text'], 'SOURCE=search')
            && str_contains($request['text'], '+79181234567'));
    }

    public function test_failed_deliveries_do_not_exhaust_the_phone_limit(): void
    {
        $this->telegram->pushStatus(503)->pushFailedConnection()->push(['ok' => false])->push(['ok' => true]);
        for ($i = 0; $i < 3; $i++) {
            $this->submit(self::CONTACT)->assertServerError();
        }

        $this->submit(self::CONTACT)->assertOk();
        $this->assertTrue($this->telegram->isEmpty());
    }

    public function test_concurrent_submission_is_not_delivered_twice(): void
    {
        $parallel = $this->prepareForm();
        $this->telegram->pushResponse(function () use ($parallel) {
            $this->postJson('/application', self::CONTACT, $parallel)->assertTooManyRequests();

            return Http::response(['ok' => true]);
        });

        $this->submit(self::CONTACT)->assertOk();
        Http::assertSentCount(1);
    }

    public function test_general_duplicates_across_ips_and_formats_do_not_extend_the_day(): void
    {
        $this->submit(self::CONTACT)->assertOk();
        $this->travel(6)->hours();
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
        $this->submit(['phone' => '8 (918) 123-45-67', 'utm_source' => 'search'] + self::CONTACT)->assertOk();
        $this->travel(17)->hours();
        $this->submit(['phone' => '9181234567', 'name' => 'Анна', 'context_id' => 3] + self::CONTACT)->assertOk();
        Http::assertSentCount(1);

        $this->travel(1)->hour();
        $this->submit(self::CONTACT)->assertOk();
        Http::assertSentCount(2);
    }

    public function test_joining_and_partner_callbacks_are_separate_from_general_requests(): void
    {
        $this->submit(self::CONTACT)->assertOk();
        $partner = ['context_type' => 'partner'] + self::CONTACT;
        $this->submit($partner + ['activity_type' => 'Автосервис'])->assertOk();
        $this->submit($partner + ['context_id' => 7])->assertOk();
        $this->submit($partner + ['context_id' => 7])->assertOk();
        Http::assertSentCount(3);
    }

    public function test_phone_limit_for_distinct_requests_is_shared_between_formats_and_ips_and_expires(): void
    {
        $service = ['context_type' => 'service'] + self::CONTACT;
        foreach (['8 (918) 123-45-67', '9181234567', '79181234567'] as $i => $phone) {
            $this->submit(['phone' => $phone, 'context_id' => $i + 1] + $service)->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1']);
        $this->submit(self::CONTACT)->assertTooManyRequests();
        Http::assertSentCount(3);

        $this->travel(11)->minutes();
        $this->submit(self::CONTACT)->assertOk();
        Http::assertSentCount(4);
    }

    public function test_ip_limit_applies_across_browsers(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->submit(['phone' => '7918123456'.$i] + self::CONTACT)->assertOk();
        }

        $this->submit(self::CONTACT, ['User-Agent' => 'Another browser'])
            ->assertTooManyRequests();
        Http::assertSentCount(10);
    }
}
