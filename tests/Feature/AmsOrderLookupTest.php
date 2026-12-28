<?php

namespace Tests\Feature;

use App\Support\AmsOrderLookup;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AmsOrderLookupTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        Http::fake();

        Schema::create('meli_orders', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('meli_account_id');
            $table->string('order_id');
            $table->string('shipping_id')->nullable();
            $table->string('pack_id')->nullable();
            $table->string('display_id')->nullable();
            $table->string('status')->nullable();
            $table->json('raw')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('meli_orders');
        DB::purge('sqlite');
        parent::tearDown();
    }

    public function test_normalizes_complete_label_numbers_without_numeric_conversion(): void
    {
        $this->assertSame('2000016903496871', AmsOrderLookup::normalize(' Pedido #PACK-2000016903496871 '));
        $this->assertSame('48848512324', AmsOrderLookup::normalize('48848512324'));
        $this->assertSame('9007199254740993', AmsOrderLookup::normalize('9007199254740993'));
        $this->assertNull(AmsOrderLookup::normalize('2000 OR 1=1'));
        $this->assertNull(AmsOrderLookup::normalize('%'));
        $this->assertNull(AmsOrderLookup::normalize('0'));
        $this->assertNull(AmsOrderLookup::normalize(''));
    }

    public function test_exact_lookup_expands_pack_and_shipping_only_inside_account_and_without_date_filter(): void
    {
        $one = $this->order(['order_id' => '2000016903496871', 'pack_id' => '2000000000000010', 'shipping_id' => '48848512324', 'display_id' => 'PACK-2000000000000010']);
        $two = $this->order(['order_id' => '2000016903496872', 'pack_id' => '', 'raw' => json_encode(['pack_id' => '2000000000000010']), 'status' => 'shipped']);
        $three = $this->order(['order_id' => '2000016903496873', 'shipping_id' => '48848512324']);
        $this->order(['meli_account_id' => 2, 'order_id' => '2000016903496871', 'pack_id' => '2000000000000010', 'shipping_id' => '48848512324']);
        $this->order(['order_id' => '20000169034968710', 'shipping_id' => '488485123240']);

        foreach (['2000016903496871', '2000000000000010', '48848512324'] as $number) {
            $this->assertEqualsCanonicalizing([$one, $two, $three], AmsOrderLookup::matchingIds($number, 1));
        }
        $this->assertSame([], AmsOrderLookup::matchingIds('200001690349', 1));
        Http::assertNothingSent();
    }

    public function test_raw_numeric_pack_and_display_id_can_be_found_exactly(): void
    {
        $raw = $this->order(['order_id' => '2000016903496874', 'raw' => '{"pack_id":9007199254740993}']);
        $display = $this->order(['order_id' => '2000016903496875', 'display_id' => 'PACK-2000000000000020']);
        $this->assertSame([$raw], AmsOrderLookup::matchingIds('9007199254740993', 1));
        $this->assertSame([$display], AmsOrderLookup::matchingIds('2000000000000020', 1));
        $this->assertSame([], AmsOrderLookup::matchingIds('9007199254740992', 1));
    }

    private function order(array $attributes): int
    {
        return DB::table('meli_orders')->insertGetId(array_merge([
            'meli_account_id' => 1,
            'status' => 'paid',
            'created_at' => now()->subMonths(3),
            'updated_at' => now()->subMonths(3),
        ], $attributes));
    }
}
