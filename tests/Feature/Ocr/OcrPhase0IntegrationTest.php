<?php

namespace Tests\Feature\Ocr;

use App\Models\Account\Role;
use App\Models\Labeling\Ocr\LabelOcrForm;
use App\Models\Labeling\Ocr\LabelOcrModel;
use App\Models\Labeling\Ocr\LabelOcrPiiViewer;
use App\Models\Labeling\Ocr\LabelOcrTemplate;
use App\Models\User;
use App\Support\UnicodeNormalizer;
use Database\Seeders\OcrModelSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OcrPhase0IntegrationTest extends TestCase
{
    use RefreshDatabase;

    private function createUserWithRole(string $slug, string $name, string $phoneSuffix): User
    {
        $role = Role::firstOrCreate(
            ['slug' => $slug],
            ['name' => $name]
        );

        return User::create([
            'role_id' => $role->id,
            'username' => "{$slug}_{$phoneSuffix}",
            'name' => $name,
            'phone' => "090000{$phoneSuffix}",
            'email' => "{$slug}_{$phoneSuffix}@example.com",
            'password' => Hash::make('secret123'),
            'status' => 'active',
        ]);
    }

    private function fakeTemplatesPayload(string $version = '1.0'): array
    {
        return [
            'templates' => [
                [
                    'template_id' => 'b1',
                    'version' => $version,
                    'kind' => 'questionnaire',
                    'title' => 'Phiếu thu thập tri thức – Người trồng vải',
                    'audience' => 'Người trồng vải',
                    'pages' => 7,
                    'fields' => [['id' => 'ma_phieu', 'type' => 'form_code', 'page' => 1]],
                ],
                [
                    'template_id' => 'b2',
                    'version' => $version,
                    'kind' => 'questionnaire',
                    'title' => 'Phiếu thu thập tri thức – Cán bộ chuyên môn',
                    'audience' => 'Cán bộ chuyên môn',
                    'pages' => 8,
                    'fields' => [['id' => 'ma_phieu', 'type' => 'form_code', 'page' => 1]],
                ],
                [
                    'template_id' => 'b3',
                    'version' => $version,
                    'kind' => 'questionnaire',
                    'title' => 'Phiếu thu thập tri thức – Hợp tác xã',
                    'audience' => 'Hợp tác xã',
                    'pages' => 6,
                    'fields' => [['id' => 'ma_phieu', 'type' => 'form_code', 'page' => 1]],
                ],
                [
                    'template_id' => 'b4',
                    'version' => $version,
                    'kind' => 'questionnaire',
                    'title' => 'Phiếu thu thập tri thức – Nhà khoa học',
                    'audience' => 'Nhà khoa học, chuyên gia',
                    'pages' => 7,
                    'fields' => [['id' => 'ma_phieu', 'type' => 'form_code', 'page' => 1]],
                ],
                [
                    'template_id' => 'ds5_b3',
                    'version' => $version,
                    'kind' => 'roster',
                    'title' => 'Danh sách ký nhận – Phiếu B3',
                    'audience' => 'Người cung cấp thông tin phiếu B3',
                    'pages' => 2,
                    'rows' => [['stt' => 1, 'ma_phieu' => 'B3-01']],
                ],
                [
                    'template_id' => 'ds6_b4',
                    'version' => $version,
                    'kind' => 'roster',
                    'title' => 'Danh sách ký nhận – Phiếu B4',
                    'audience' => 'Người cung cấp thông tin phiếu B4',
                    'pages' => 2,
                    'rows' => [['stt' => 1, 'ma_phieu' => 'B4-01']],
                ],
            ],
        ];
    }

    public function test_guest_and_regular_user_cannot_access_ocr_routes(): void
    {
        $this->get('/labeler/ocr')->assertRedirect(route('login'));

        $user = $this->createUserWithRole('user', 'Người dùng thường', '1001');

        $this->actingAs($user)->getJson('/labeler/ocr')->assertForbidden();
        $this->actingAs($user)->getJson('/labeler/ocr/templates')->assertForbidden();
        $this->actingAs($user)->getJson('/labeler/ocr/models')->assertForbidden();
        $this->actingAs($user)->getJson('/labeler/ocr/export')->assertForbidden();
    }

    public function test_manager_can_access_non_admin_ocr_pages_and_is_blocked_from_admin_pages(): void
    {
        Http::fake([
            '*/v1/health' => Http::response(['ok' => true, 'status' => 'ok'], 200),
        ]);

        $manager = $this->createUserWithRole('manager', 'Cán bộ quản lý', '1002');

        $this->actingAs($manager)->get('/labeler/ocr')
            ->assertOk()
            ->assertSee('Số Hoá Phiếu (OCR)')
            ->assertSee('Phiếu khảo sát')
            ->assertDontSee(route('labeler.ocr.models.index'));

        $this->actingAs($manager)->get('/labeler/ocr/templates')->assertOk();
        $this->actingAs($manager)->get('/labeler/ocr/export')->assertOk();

        $this->actingAs($manager)->getJson('/labeler/ocr/models')->assertForbidden();
        $this->actingAs($manager)->postJson('/labeler/ocr/templates/sync')->assertForbidden();
    }

    public function test_admin_can_access_all_ocr_pages_including_models(): void
    {
        Http::fake([
            '*/v1/health' => Http::response(['ok' => true, 'status' => 'ok'], 200),
        ]);

        $admin = $this->createUserWithRole('admin', 'Quản trị viên', '1003');

        $this->actingAs($admin)->get('/labeler/ocr')
            ->assertOk()
            ->assertSee('Mô hình OCR');

        $this->actingAs($admin)->get('/labeler/ocr/templates')->assertOk();
        $this->actingAs($admin)->get('/labeler/ocr/models')->assertOk();
        $this->actingAs($admin)->get('/labeler/ocr/export')->assertOk();
    }

    public function test_admin_and_artisan_can_sync_templates_and_preserve_previous_versions(): void
    {
        config(['services.ocr.token' => 'test-ocr-secret']);

        Http::fake([
            '*/v1/health' => Http::response(['ok' => true], 200),
            '*/v1/templates' => Http::sequence()
                ->push($this->fakeTemplatesPayload('1.0'), 200)
                ->push($this->fakeTemplatesPayload('1.1'), 200),
        ]);

        $admin = $this->createUserWithRole('admin', 'Quản trị viên', '1004');

        $this->actingAs($admin)
            ->post('/labeler/ocr/templates/sync')
            ->assertRedirect(route('labeler.ocr.templates.index'))
            ->assertSessionHas('success');

        $this->assertDatabaseCount('label_ocr_templates', 6);
        $this->assertDatabaseHas('label_ocr_templates', [
            'template_id' => 'b2',
            'version' => '1.0',
            'pages' => 8,
        ]);

        $this->artisan('ocr:sync-templates')
            ->assertExitCode(0);

        $this->assertDatabaseCount('label_ocr_templates', 12);
        $this->assertSame(
            2,
            LabelOcrTemplate::query()->where('template_id', 'b1')->count()
        );

        Http::assertSent(function ($request) {
            return str_ends_with($request->url(), '/v1/templates')
                && $request->hasHeader('X-OCR-Token', 'test-ocr-secret');
        });
    }

    public function test_sync_handles_offline_ocr_service_gracefully(): void
    {
        Http::fake([
            '*/v1/templates' => fn () => throw new ConnectionException('Connection refused'),
        ]);

        $admin = $this->createUserWithRole('admin', 'Quản trị viên', '1005');

        $this->actingAs($admin)
            ->post('/labeler/ocr/templates/sync')
            ->assertRedirect(route('labeler.ocr.templates.index'))
            ->assertSessionHas('error');

        $this->artisan('ocr:sync-templates')->assertExitCode(1);
    }

    public function test_ocr_model_seeder_is_idempotent_and_secrets_are_encrypted_and_masked(): void
    {
        $this->seed(OcrModelSeeder::class);
        $this->seed(OcrModelSeeder::class);

        $this->assertDatabaseCount('label_ocr_models', 6);
        $this->assertDatabaseHas('label_ocr_models', [
            'provider' => 'mock',
            'enabled' => true,
        ]);

        $onlineModel = LabelOcrModel::query()->where('provider', 'openai_compatible')->firstOrFail();
        $onlineModel->secret = 'sk-test-key-9876';
        $onlineModel->save();

        $rawSecret = DB::table('label_ocr_models')->where('id', $onlineModel->id)->value('secret');
        $this->assertNotSame('sk-test-key-9876', $rawSecret);

        $fresh = $onlineModel->fresh();
        $this->assertSame('sk-test-key-9876', $fresh->secret);
        $this->assertSame('••••9876', $fresh->masked_secret);
        $this->assertArrayNotHasKey('secret', $fresh->toArray());
    }

    public function test_roster_forms_require_pii_viewer_permission_for_managers(): void
    {
        Http::fake([
            '*/v1/health' => Http::response(['ok' => true], 200),
        ]);

        $admin = $this->createUserWithRole('admin', 'Quản trị viên', '1006');
        $manager = $this->createUserWithRole('manager', 'Cán bộ quản lý', '1007');

        LabelOcrTemplate::create([
            'template_id' => 'b2',
            'version' => '1.0',
            'kind' => 'questionnaire',
            'title' => 'Phiếu B2',
            'pages' => 8,
            'schema' => ['fields' => []],
        ]);

        LabelOcrTemplate::create([
            'template_id' => 'ds5_b3',
            'version' => '1.0',
            'kind' => 'roster',
            'title' => 'Danh sách DS5',
            'pages' => 2,
            'schema' => ['rows' => []],
        ]);

        LabelOcrForm::create([
            'template_id' => 'b2',
            'template_version' => '1.0',
            'code' => 'B2-001',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);

        LabelOcrForm::create([
            'template_id' => 'ds5_b3',
            'template_version' => '1.0',
            'code' => 'DS5-001',
            'status' => 'ready',
            'created_by' => $admin->id,
        ]);

        $this->actingAs($manager)->get('/labeler/ocr')
            ->assertOk()
            ->assertSee('B2-001')
            ->assertDontSee('DS5-001');

        LabelOcrPiiViewer::create([
            'user_id' => $manager->id,
            'granted_by' => $admin->id,
        ]);

        $this->actingAs($manager)->get('/labeler/ocr')
            ->assertOk()
            ->assertSee('B2-001')
            ->assertSee('DS5-001');
    }

    public function test_unicode_normalizer_converts_nfd_to_nfc(): void
    {
        if (! class_exists(\Normalizer::class)) {
            $this->markTestSkipped('ext-intl Normalizer không khả dụng trong môi trường test.');
        }

        $nfd = "Tie\u{0302}\u{0301}ng Vie\u{0323}\u{0302}t";
        $nfc = UnicodeNormalizer::nfc($nfd);

        $this->assertSame('Tiếng Việt', $nfc);
    }
}
