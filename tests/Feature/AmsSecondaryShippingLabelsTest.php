<?php

namespace Tests\Feature;

use App\Models\MeliAccount;
use App\Models\MeliOrder;
use App\Models\MeliOrderItem;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AmsSecondaryShippingLabelsTest extends TestCase
{
    private User $owner;

    private MeliAccount $primaryAccount;

    private MeliAccount $secondaryAccount;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        config()->set('services.meli.client_id', 'test-client-id');
        config()->set('services.meli.client_secret', 'test-client-secret');
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->string('role', 32)->default('operations');
            $table->string('meli_id')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('official_store_id')->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->rememberToken();
            $table->text('two_factor_secret')->nullable();
            $table->text('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('meli_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->string('meli_user_id');
            $table->string('nickname')->nullable();
            $table->unsignedBigInteger('official_store_id')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('meli_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('meli_account_id')->nullable();
            $table->string('order_id')->unique();
            $table->string('status')->nullable();
            $table->string('shipping_id')->nullable();
            $table->string('shipping_status')->nullable();
            $table->string('shipping_substatus')->nullable();
            $table->string('display_id')->nullable();
            $table->json('shipping_raw')->nullable();
            $table->json('raw')->nullable();
            $table->timestamps();
        });

        Schema::create('meli_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('meli_order_id');
            $table->string('item_id')->nullable();
            $table->string('sku')->nullable();
            $table->string('title')->nullable();
            $table->string('variation_text')->nullable();
            $table->integer('quantity')->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->timestamps();
        });

        $this->owner = User::factory()->create([
            'meli_id' => '139184271',
            'access_token' => 'primary-token-1',
            'refresh_token' => 'primary-refresh-1',
            'expires_at' => now()->addHours(4),
        ]);

        $this->primaryAccount = MeliAccount::query()->create([
            'user_id' => $this->owner->id,
            'meli_user_id' => '139184271',
            'nickname' => 'Cuenta Principal',
            'access_token' => 'primary-token-1',
            'refresh_token' => 'primary-refresh-1',
            'expires_at' => now()->addHours(4),
            'is_default' => true,
        ]);

        $this->secondaryAccount = MeliAccount::query()->create([
            'user_id' => $this->owner->id,
            'meli_user_id' => '3546871162',
            'nickname' => 'Cuenta Secundaria',
            'access_token' => 'secondary-token-2',
            'refresh_token' => 'secondary-refresh-2',
            'expires_at' => now()->addHours(4),
            'is_default' => false,
        ]);

        $this->actingAs($this->owner);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach (['meli_order_items', 'meli_orders', 'meli_accounts', 'users'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::purge('sqlite');
        parent::tearDown();
    }

    public function test_secondary_pdf_label_uses_secondary_token_and_returns_pdf(): void
    {
        $this->createOrderWithItem($this->secondaryAccount, '2000019990372782', '48729621121', 'SKU-SEC-1', 'Filtro Secundario');

        Http::fake(function (Request $request) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer secondary-token-2'));
            $this->assertSame('48729621121', $request['shipment_ids']);
            $this->assertSame('pdf', $request['response_type']);

            return Http::response('%PDF-1.4 fake-pdf-content', 200, ['Content-Type' => 'application/pdf']);
        });

        $response = $this->withHeaders(['Accept' => 'application/pdf'])
            ->get(route('ams.secondary.shipping_label', [
                'shippingId' => '48729621121',
                'account_id' => $this->secondaryAccount->id,
            ]));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('%PDF-1.4 fake-pdf-content', $response->getContent());
    }

    public function test_secondary_pdf_failure_returns_http_error_for_fetch_and_logs_structured_context_without_tokens(): void
    {
        $this->createOrderWithItem($this->secondaryAccount, '2000019990372782', '48729621121', 'SKU-SEC-1', 'Filtro');

        Log::spy();

        Http::fake([
            'https://api.mercadolibre.com/shipment_labels*' => Http::response([
                'error' => 'COH-SSA-forbidden',
                'message' => 'Forbidden',
            ], 403, ['Content-Type' => 'application/json']),
        ]);

        $response = $this->withHeaders(['Accept' => 'application/pdf'])
            ->get(route('ams.secondary.shipping_label', [
                'shippingId' => '48729621121',
                'account_id' => $this->secondaryAccount->id,
            ]));

        // Must NOT return a 302 redirect (which would silently fail in ShippingLabelPrint.jsx fetch)
        $response->assertStatus(403);
        $this->assertStringContainsString('HTTP 403', $response->getContent());
        $this->assertStringNotContainsString('secondary-token-2', $response->getContent());
        // No fallback to primary account
        $this->assertCount(1, Http::recorded());

        Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context): bool {
            return $message === 'AMS secondary shipping label failed'
                && ($context['shipping_id'] ?? null) === '48729621121'
                && ($context['order_id'] ?? null) === '2000019990372782'
                && ($context['meli_account_id'] ?? null) === $this->secondaryAccount->id
                && ($context['meli_user_id'] ?? null) === '3546871162'
                && ($context['http_status'] ?? null) === 403
                && ($context['label_type'] ?? null) === 'pdf'
                && ($context['meli_error_code'] ?? null) === 'COH-SSA-forbidden'
                && str_contains((string) ($context['content_type'] ?? ''), 'application/json')
                && ! str_contains(json_encode($context) ?: '', 'secondary-token-2');
        })->once();
    }

    public function test_secondary_zip_download_and_raw_zpl_extraction_merge_pack_items(): void
    {
        $this->createOrderWithItem($this->secondaryAccount, '2000019979999880', '48724935428', 'SKU-A', 'Producto Alpha');
        $this->createOrderWithItem($this->secondaryAccount, '2000019979999881', '48724935428', 'SKU-B', 'Producto Beta');

        $zipBinary = $this->makeZplZip("^XA\n^FO50,50^FDGUIA ML^FS\n^XZ");

        Http::fake(function (Request $request) use ($zipBinary) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer secondary-token-2'));
            $this->assertSame('zpl2', $request['response_type']);

            return Http::response($zipBinary, 200, ['Content-Type' => 'application/zip']);
        });

        $download = $this->get(route('ams.secondary.shipping_label_zpl', [
            'shippingId' => '48724935428',
            'account_id' => $this->secondaryAccount->id,
        ]));
        $download->assertOk();
        $download->assertHeader('Content-Type', 'application/zip');
        $this->assertSame($zipBinary, $download->getContent());

        $raw = $this->get(route('ams.secondary.shipping_label_zpl_raw', [
            'shippingId' => '48724935428',
            'account_id' => $this->secondaryAccount->id,
        ]));
        $raw->assertOk();
        $this->assertStringContainsString('^XA', $raw->getContent());
        $this->assertStringContainsString('^XZ', $raw->getContent());
        $this->assertStringContainsString('SKU: SKU-A', $raw->getContent());
        $this->assertStringContainsString('SKU: SKU-B', $raw->getContent());
    }

    public function test_unauthorized_account_or_foreign_shipment_returns_403_with_zero_http_calls(): void
    {
        $this->createOrderWithItem($this->primaryAccount, '2000010000000001', '48000000001', 'SKU-P1', 'Producto Principal');

        $otherUser = User::factory()->create();
        $otherSecondary = MeliAccount::query()->create([
            'user_id' => $otherUser->id,
            'meli_user_id' => '7777777777',
            'nickname' => 'Cuenta Ajena',
            'access_token' => 'foreign-token',
            'is_default' => false,
        ]);
        $this->createOrderWithItem($otherSecondary, '2000010000000002', '48000000002', 'SKU-F1', 'Producto Ajeno');

        Http::fake();

        // Primary shipment via secondary endpoint -> 403
        $this->withHeaders(['Accept' => 'application/pdf'])
            ->get(route('ams.secondary.shipping_label', ['shippingId' => '48000000001']))
            ->assertStatus(403);

        // Foreign user's secondary shipment -> 403
        $this->get(route('ams.secondary.shipping_label_zpl_raw', ['shippingId' => '48000000002']))
            ->assertStatus(403);

        // Explicit unauthorized account_id (primary account id) -> 403
        $this->get(route('ams.secondary.shipping_label_zpl_raw', [
            'shippingId' => '48000000001',
            'account_id' => $this->primaryAccount->id,
        ]))->assertStatus(403);

        $this->assertCount(0, Http::recorded());
    }

    public function test_explicit_account_id_selects_exact_secondary_account_and_order(): void
    {
        $thirdAccount = MeliAccount::query()->create([
            'user_id' => $this->owner->id,
            'meli_user_id' => '9988776655',
            'nickname' => 'Cuenta Terciaria',
            'access_token' => 'tertiary-token-3',
            'refresh_token' => 'tertiary-refresh-3',
            'expires_at' => now()->addHours(4),
            'is_default' => false,
        ]);

        $this->createOrderWithItem($this->secondaryAccount, '2000019990372782', '48729621121', 'SKU-2', 'Prod 2');
        $this->createOrderWithItem($thirdAccount, '2000019990372799', '48729621199', 'SKU-3', 'Prod 3');

        Http::fake(function (Request $request) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer tertiary-token-3'));

            return Http::response('%PDF-1.4 tertiary-pdf', 200, ['Content-Type' => 'application/pdf']);
        });

        // Passing mismatched account_id (account 2 for account 3's shipment) must return 403
        $this->withHeaders(['Accept' => 'application/pdf'])
            ->get(route('ams.secondary.shipping_label', [
                'shippingId' => '48729621199',
                'account_id' => $this->secondaryAccount->id,
            ]))
            ->assertStatus(403);

        $this->assertCount(0, Http::recorded());

        // Passing matching account_id succeeds with tertiary token
        $this->withHeaders(['Accept' => 'application/pdf'])
            ->get(route('ams.secondary.shipping_label', [
                'shippingId' => '48729621199',
                'account_id' => $thirdAccount->id,
            ]))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_secondary_label_refreshes_token_once_on_401_without_touching_primary_account(): void
    {
        $this->createOrderWithItem($this->secondaryAccount, '2000019990372782', '48729621121', 'SKU-SEC-1', 'Filtro');

        $labelCalls = 0;
        Http::fake(function (Request $request) use (&$labelCalls) {
            if ($request->url() === 'https://api.mercadolibre.com/oauth/token') {
                $this->assertSame('secondary-refresh-2', $request['refresh_token']);

                return Http::response([
                    'access_token' => 'secondary-token-2-new',
                    'refresh_token' => 'secondary-refresh-2-new',
                    'expires_in' => 21600,
                ], 200);
            }

            if (str_starts_with($request->url(), 'https://api.mercadolibre.com/shipment_labels')) {
                $labelCalls++;
                if ($labelCalls === 1) {
                    $this->assertTrue($request->hasHeader('Authorization', 'Bearer secondary-token-2'));

                    return Http::response(['error' => 'unauthorized', 'message' => 'invalid_token'], 401);
                }

                $this->assertTrue($request->hasHeader('Authorization', 'Bearer secondary-token-2-new'));

                return Http::response('%PDF-1.4 refreshed-pdf', 200, ['Content-Type' => 'application/pdf']);
            }

            return Http::response(['error' => 'unexpected'], 500);
        });

        $response = $this->withHeaders(['Accept' => 'application/pdf'])
            ->get(route('ams.secondary.shipping_label', [
                'shippingId' => '48729621121',
                'account_id' => $this->secondaryAccount->id,
            ]));

        $response->assertOk();
        $this->assertSame('%PDF-1.4 refreshed-pdf', $response->getContent());
        $this->assertSame(2, $labelCalls);

        $this->assertSame('secondary-token-2-new', $this->secondaryAccount->fresh()->access_token);
        $this->assertSame('primary-token-1', $this->primaryAccount->fresh()->access_token);
        $this->assertSame('primary-token-1', $this->owner->fresh()->access_token);
    }

    public function test_primary_account_pdf_and_zpl_printing_regression(): void
    {
        $this->createOrderWithItem($this->primaryAccount, '2000010000000055', '48000000055', 'SKU-MAIN-1', 'Bomba Principal');

        Http::fake(function (Request $request) {
            $this->assertTrue($request->hasHeader('Authorization', 'Bearer primary-token-1'));

            if ($request['response_type'] === 'pdf') {
                return Http::response('%PDF-1.4 primary-pdf', 200, ['Content-Type' => 'application/pdf']);
            }

            return Http::response("^XA\n^FO50,50^FDGUIA PRINCIPAL^FS\n^XZ", 200, ['Content-Type' => 'text/plain']);
        });

        $pdfResponse = $this->get(route('ams.pedidos.shipping_label', ['shippingId' => '48000000055']));
        $pdfResponse->assertOk();
        $pdfResponse->assertHeader('Content-Type', 'application/pdf');
        $this->assertSame('%PDF-1.4 primary-pdf', $pdfResponse->getContent());

        $zplResponse = $this->get(route('ams.pedidos.shipping_label_zpl_raw', ['shippingId' => '48000000055']));
        $zplResponse->assertOk();
        $this->assertStringContainsString('SKU: SKU-MAIN-1', $zplResponse->getContent());
    }

    private function createOrderWithItem(
        MeliAccount $account,
        string $orderId,
        string $shippingId,
        string $sku,
        string $title
    ): MeliOrder {
        $order = MeliOrder::query()->create([
            'meli_account_id' => $account->id,
            'order_id' => $orderId,
            'status' => 'paid',
            'shipping_id' => $shippingId,
            'shipping_status' => 'ready_to_ship',
            'shipping_substatus' => 'ready_to_print',
            'display_id' => 'SHIP-'.$shippingId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        MeliOrderItem::query()->create([
            'meli_order_id' => $order->id,
            'item_id' => 'MLM123456',
            'sku' => $sku,
            'title' => $title,
            'quantity' => 1,
            'unit_price' => 100,
        ]);

        return $order;
    }

    private function makeZplZip(string $zplContent): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'test_zpl_');
        $zip = new \ZipArchive();
        $zip->open($tmp, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('Etiqueta de envio.txt', $zplContent);
        $zip->close();
        $binary = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $binary;
    }
}
