<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\PublishSyscomMeliProductJob;
use App\Jobs\QueueCategorizedSyscomMarketmaxJob;
use App\Models\SyscomMeliQueue;
use App\Models\SyscomProduct;
use App\Models\User;
use App\Services\SyscomApiService;
use App\Services\SyscomMeliPublishService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mockery;
use Tests\TestCase;

class SyscomDirectImportReconciliationTest extends TestCase
{
    private User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('app.key', 'base64:'.base64_encode(str_repeat('a', 32)));
        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        config()->set('syscom.api_delay_us', 0);
        config()->set('syscom.sucursal_nombre', 'hermosillo');
        config()->set('syscom.sucursal_codigo', 'HERMOSILLO');
        DB::purge('sqlite');

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password')->nullable();
            $table->string('meli_id')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('role')->default(User::ROLE_ADMIN);
            $table->timestamps();
        });

        Schema::create('meli_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable();
            $table->string('meli_user_id');
            $table->string('nickname')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('syscom_products', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('syscom_producto_id')->unique();
            $table->string('modelo')->nullable();
            $table->string('titulo')->nullable();
            $table->string('marca')->nullable();
            $table->string('sat_key')->nullable();
            $table->string('codigo_barra')->nullable();
            $table->text('descripcion')->nullable();
            $table->decimal('precio_lista', 12, 2)->default(0);
            $table->decimal('precio_especial', 12, 2)->default(0);
            $table->decimal('precio_descuento', 12, 2)->default(0);
            $table->integer('total_existencia')->default(0);
            $table->integer('stock_hermosillo')->default(0);
            $table->json('existencia')->nullable();
            $table->string('img_portada')->nullable();
            $table->json('imagenes')->nullable();
            $table->string('link')->nullable();
            $table->string('link_privado')->nullable();
            $table->json('categorias')->nullable();
            $table->unsignedBigInteger('syscom_primary_category_id')->nullable();
            $table->string('syscom_primary_category_name')->nullable();
            $table->string('unidad_medida')->nullable();
            $table->string('peso')->nullable();
            $table->string('alto')->nullable();
            $table->string('largo')->nullable();
            $table->string('ancho')->nullable();
            $table->json('raw_list')->nullable();
            $table->json('raw_detail')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();
        });

        Schema::create('syscom_meli_queues', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id');
            $table->unsignedBigInteger('syscom_product_id')->nullable();
            $table->unsignedBigInteger('syscom_producto_id');
            $table->string('branch_code')->nullable();
            $table->string('status')->default('pending_price');
            $table->string('mlm')->nullable();
            $table->text('publish_error')->nullable();
            $table->timestamps();
        });

        Schema::create('syscom_meli_category_maps', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('syscom_category_id');
            $table->string('meli_category_id');
            $table->boolean('approved')->default(false);
            $table->timestamps();
        });

        Schema::create('syscom_meli_product_category_overrides', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('syscom_product_id');
            $table->string('meli_category_id');
            $table->boolean('approved')->default(false);
            $table->timestamps();
        });

        $this->adminUser = new User();
        $this->adminUser->forceFill([
            'name' => 'Admin SYSCOM',
            'email' => 'syscom-admin@example.test',
            'password' => 'secret',
            'meli_id' => '139184271',
            'access_token' => 'token-valid',
            'role' => User::ROLE_ADMIN,
        ])->save();
    }

    protected function tearDown(): void
    {
        foreach ([
            'syscom_meli_product_category_overrides',
            'syscom_meli_category_maps',
            'syscom_meli_queues',
            'syscom_products',
            'meli_accounts',
            'users',
        ] as $table) {
            Schema::dropIfExists($table);
        }
        DB::purge('sqlite');
        parent::tearDown();
    }

    /**
     * Cambio 1: Importación directa por --producto-id de producto agotado (stock 0),
     * imágenes con claves url e imagen, conservación de precios existentes e idempotencia en SyscomMeliQueue.
     */
    public function test_direct_import_out_of_stock_images_and_idempotent_queue(): void
    {
        $syscomMock = Mockery::mock(SyscomApiService::class);
        $syscomMock->shouldReceive('getAccessToken')->andReturn('syscom-token');
        $syscomMock->shouldReceive('resolveBranchCodeByName')->andReturn('HERMOSILLO');
        $syscomMock->shouldReceive('getProduct')
            ->with('syscom-token', 987654, 'HERMOSILLO')
            ->twice()
            ->andReturn([
                'producto_id' => 987654,
                'modelo' => 'DS-2CD1023G2-I',
                'titulo' => 'Cámara IP Bullet 2MP',
                'marca' => 'HIKVISION',
                'total_existencia' => 0,
                'existencia' => ['nuevo' => 0],
                'precios' => [
                    'precio_lista' => 1250.00,
                    'precio_especial' => 980.50,
                    'precio_descuento' => 910.00,
                ],
                'imagenes' => [
                    ['url' => 'https://ftp3.syscom.mx/img1.jpg'],
                    ['imagen' => 'https://ftp3.syscom.mx/img2.jpg'],
                ],
                'categorias' => [
                    ['id' => '22', 'nombre' => 'Videovigilancia', 'nivel' => 1],
                ],
            ]);

        $this->app->instance(SyscomApiService::class, $syscomMock);

        // 1) Primera importación directa: debe guardar stock_hermosillo=0 (NO fabricar 1) y ambas imágenes (url + imagen)
        $exit1 = Artisan::call('syscom:sync-products', [
            '--user_id' => (string) $this->adminUser->id,
            '--producto-id' => '987654',
            '--no-progress' => true,
        ]);

        $this->assertSame(0, $exit1);

        $product = SyscomProduct::query()->where('syscom_producto_id', 987654)->firstOrFail();
        $this->assertSame(0, (int) $product->stock_hermosillo, 'Consulta directa por ID no debe asumir stock positivo en Hermosillo');
        $this->assertSame(0, (int) $product->total_existencia);
        $this->assertSame([
            ['url' => 'https://ftp3.syscom.mx/img1.jpg'],
            ['url' => 'https://ftp3.syscom.mx/img2.jpg'],
        ], $product->imagenes);

        $queue = SyscomMeliQueue::query()
            ->where('user_id', $this->adminUser->id)
            ->where('syscom_producto_id', 987654)
            ->firstOrFail();
        $this->assertSame('pending_price', $queue->status);
        $this->assertSame($product->id, (int) $queue->syscom_product_id);

        // Simulamos que ya fue publicado con MLM; una re-importación debe ser idempotente sin degradar status/mlm
        $queue->update(['status' => 'published', 'mlm' => 'MLM99887766']);

        $exit2 = Artisan::call('syscom:sync-products', [
            '--user_id' => (string) $this->adminUser->id,
            '--producto-id' => '987654',
            '--no-progress' => true,
        ]);

        $this->assertSame(0, $exit2);
        $this->assertSame(1, SyscomMeliQueue::query()->where('syscom_producto_id', 987654)->count());
        $queue->refresh();
        $this->assertSame('published', $queue->status);
        $this->assertSame('MLM99887766', $queue->mlm);
    }

    /**
     * Cambio 1: Validación de exclusión mutua (--producto-id con --busqueda/--sweep) y validación de producto_id devuelto.
     */
    public function test_direct_import_rejects_conflicting_flags_and_mismatched_returned_id(): void
    {
        $syscomMock = Mockery::mock(SyscomApiService::class);
        $syscomMock->shouldReceive('getAccessToken')->andReturn('syscom-token');
        $syscomMock->shouldReceive('resolveBranchCodeByName')->andReturn('HERMOSILLO');
        $syscomMock->shouldReceive('getProduct')
            ->with('syscom-token', 555111, 'HERMOSILLO')
            ->once()
            ->andReturn(['producto_id' => 999999, 'modelo' => 'WRONG']);
        $this->app->instance(SyscomApiService::class, $syscomMock);

        $conflictExit = Artisan::call('syscom:sync-products', [
            '--user_id' => (string) $this->adminUser->id,
            '--producto-id' => '555111',
            '--busqueda' => 'hikvision',
            '--no-progress' => true,
        ]);
        $this->assertSame(1, $conflictExit);

        $mismatchExit = Artisan::call('syscom:sync-products', [
            '--user_id' => (string) $this->adminUser->id,
            '--producto-id' => '555111',
            '--no-progress' => true,
        ]);
        $this->assertSame(1, $mismatchExit);
        $this->assertSame(0, SyscomProduct::query()->count());
    }

    /**
     * Cambio 2: SyscomMeliController::importSearchFromSyscom importa directo con --producto-id para búsquedas numéricas,
     * valida permisos/token de usuario y cuenta correctamente el producto importado.
     */
    public function test_controller_import_search_uses_direct_product_id_and_enforces_user_guards(): void
    {
        // Usuario sin access_token -> rechazado con error
        $unlinked = new User();
        $unlinked->forceFill([
            'name' => 'Sin ML',
            'email' => 'unlinked@example.test',
            'password' => 'secret',
            'access_token' => null,
            'role' => User::ROLE_ADMIN,
        ])->save();

        // Usuario sin permiso (rol operativo básico) -> 403
        $unauthorized = new User();
        $unauthorized->forceFill([
            'name' => 'Operador',
            'email' => 'operator@example.test',
            'password' => 'secret',
            'access_token' => 'token-op',
            'role' => 'operador',
        ])->save();

        $this->actingAs($unauthorized)
            ->post(route('syscom.meli.import_search'), ['q' => '123456'])
            ->assertForbidden();

        $this->actingAs($unlinked)
            ->post(route('syscom.meli.import_search'), ['q' => '123456'])
            ->assertRedirect()
            ->assertSessionHas('error');

        // Usuario autorizado -> llama --producto-id y redirige con conteo correcto
        $syscomMock = Mockery::mock(SyscomApiService::class);
        $syscomMock->shouldReceive('getAccessToken')->andReturn('syscom-token');
        $syscomMock->shouldReceive('resolveBranchCodeByName')->andReturn('HERMOSILLO');
        $syscomMock->shouldReceive('getProduct')
            ->with('syscom-token', 223344, 'HERMOSILLO')
            ->once()
            ->andReturn([
                'producto_id' => 223344,
                'modelo' => 'UBNT-TEST',
                'titulo' => 'Antena Ubiquiti',
                'marca' => 'UBIQUITI',
                'total_existencia' => 5,
                'existencia' => ['HERMOSILLO' => 3],
                'precios' => ['precio_lista' => 2000.00],
            ]);
        $this->app->instance(SyscomApiService::class, $syscomMock);

        $resp = $this->actingAs($this->adminUser)
            ->post(route('syscom.meli.import_search'), ['q' => '223344']);

        $resp->assertRedirect(route('syscom.meli.index', ['q' => '223344']));
        $resp->assertSessionHas('ok');
        $this->assertDatabaseHas('syscom_products', [
            'syscom_producto_id' => 223344,
            'stock_hermosillo' => 3,
        ]);
    }

    /**
     * Cambio 3 (conservado intacto): QueueCategorizedSyscomMarketmaxJob conserva where('stock_hermosillo', '>', 0)
     * y jamás encola productos agotados (stock_hermosillo = 0) para publicación masiva.
     */
    public function test_queue_categorized_marketmax_preserves_positive_stock_filter_and_never_enqueues_zero_stock(): void
    {
        Queue::fake();

        DB::table('syscom_meli_category_maps')->insert([
            'syscom_category_id' => '22',
            'meli_category_id' => 'MLM1234',
            'approved' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $zeroStock = new SyscomProduct();
        $zeroStock->forceFill([
            'syscom_producto_id' => 700001,
            'modelo' => 'ZERO-STK',
            'titulo' => 'Producto Agotado',
            'stock_hermosillo' => 0,
            'total_existencia' => 0,
            'syscom_primary_category_id' => 22,
        ])->save();

        $inStock = new SyscomProduct();
        $inStock->forceFill([
            'syscom_producto_id' => 700002,
            'modelo' => 'IN-STK',
            'titulo' => 'Producto Disponible',
            'stock_hermosillo' => 4,
            'total_existencia' => 4,
            'syscom_primary_category_id' => 22,
        ])->save();

        $publishMock = Mockery::mock(SyscomMeliPublishService::class);
        $publishMock->shouldReceive('resolveOfficialStoreId')->with('marketmax')->andReturn(281112);

        (new QueueCategorizedSyscomMarketmaxJob($this->adminUser->id, 50))->handle($publishMock);

        Queue::assertPushed(PublishSyscomMeliProductJob::class, 1);
        Queue::assertPushed(
            PublishSyscomMeliProductJob::class,
            fn (PublishSyscomMeliProductJob $job): bool => $job->productId === $inStock->id,
        );
        Queue::assertNotPushed(
            PublishSyscomMeliProductJob::class,
            fn (PublishSyscomMeliProductJob $job): bool => $job->productId === $zeroStock->id,
        );
    }

    /**
     * Corrección preventiva: --producto-id inválido (0, -1, abc, 123abc, fuera de rango, vacío)
     * debe fallar ANTES de llamar a SYSCOM y sin disparar importación general ni escrituras en BD.
     */
    public function test_invalid_producto_id_fails_without_calling_syscom_or_writing_db(): void
    {
        $syscomMock = Mockery::mock(SyscomApiService::class);
        $syscomMock->shouldNotReceive('getAccessToken');
        $syscomMock->shouldNotReceive('resolveBranchCodeByName');
        $syscomMock->shouldNotReceive('getProduct');
        $syscomMock->shouldNotReceive('searchProducts');
        $this->app->instance(SyscomApiService::class, $syscomMock);

        foreach (['0', '-1', 'abc', '123abc', '99999999999999999999', '2147483648', ''] as $invalid) {
            $exit = Artisan::call('syscom:sync-products', [
                '--user_id' => (string) $this->adminUser->id,
                '--producto-id' => $invalid,
                '--no-progress' => true,
            ]);

            $this->assertSame(1, $exit, "Se esperaba fallo para --producto-id='{$invalid}'");
        }

        $this->assertSame(0, SyscomProduct::query()->count());
        $this->assertSame(0, SyscomMeliQueue::query()->count());
    }

    /**
     * Conservación de precios existentes ante una respuesta parcial de SYSCOM (sin precios o en 0).
     */
    public function test_direct_import_preserves_existing_prices_on_partial_syscom_response(): void
    {
        $existing = new SyscomProduct();
        $existing->forceFill([
            'syscom_producto_id' => 334455,
            'modelo' => 'HIK-PARTIAL',
            'titulo' => 'Cámara Original',
            'precio_lista' => 1850.00,
            'precio_especial' => 1420.50,
            'precio_descuento' => 1310.00,
            'stock_hermosillo' => 2,
            'total_existencia' => 5,
        ])->save();

        $syscomMock = Mockery::mock(SyscomApiService::class);
        $syscomMock->shouldReceive('getAccessToken')->andReturn('syscom-token');
        $syscomMock->shouldReceive('resolveBranchCodeByName')->andReturn('HERMOSILLO');
        $syscomMock->shouldReceive('getProduct')
            ->with('syscom-token', 334455, 'HERMOSILLO')
            ->once()
            ->andReturn([
                'producto_id' => 334455,
                'modelo' => 'HIK-PARTIAL',
                'titulo' => 'Cámara Actualizada Parcial',
                'total_existencia' => 0,
                'existencia' => ['nuevo' => 0],
                'precios' => [], // respuesta parcial sin precios
            ]);
        $this->app->instance(SyscomApiService::class, $syscomMock);

        $exit = Artisan::call('syscom:sync-products', [
            '--user_id' => (string) $this->adminUser->id,
            '--producto-id' => '334455',
            '--no-progress' => true,
        ]);

        $this->assertSame(0, $exit);
        $existing->refresh();
        $this->assertSame(0, (int) $existing->stock_hermosillo);
        $this->assertEqualsWithDelta(1850.00, (float) $existing->precio_lista, 0.01);
        $this->assertEqualsWithDelta(1420.50, (float) $existing->precio_especial, 0.01);
        $this->assertEqualsWithDelta(1310.00, (float) $existing->precio_descuento, 0.01);
    }

    /**
     * Compatibilidad con búsqueda tradicional por texto y comportamiento documentado para modelos numéricos.
     */
    public function test_controller_traditional_text_search_and_numeric_model_behavior(): void
    {
        // 1) Búsqueda tradicional por texto en importSearchFromSyscom usa --busqueda (NO --producto-id)
        $syscomMock = Mockery::mock(SyscomApiService::class);
        $syscomMock->shouldReceive('getAccessToken')->andReturn('syscom-token');
        $syscomMock->shouldReceive('resolveBranchCodeByName')->andReturn('HERMOSILLO');
        $syscomMock->shouldReceive('searchProducts')
            ->once()
            ->with('syscom-token', 'HERMOSILLO', 1, true, Mockery::on(fn (array $f): bool => ($f['busqueda'] ?? null) === 'HIKVISION'))
            ->andReturn([
                'pagina' => 1,
                'paginas' => 1,
                'productos' => [
                    [
                        'producto_id' => 881122,
                        'modelo' => 'HIKVISION-CAM',
                        'titulo' => 'Cámara HIKVISION 4MP',
                        'marca' => 'HIKVISION',
                        'total_existencia' => 4,
                        'existencia' => ['HERMOSILLO' => 4],
                        'precios' => ['precio_lista' => 1100.00],
                    ],
                ],
            ]);
        $syscomMock->shouldReceive('getProduct')
            ->once()
            ->with('syscom-token', 881122, 'HERMOSILLO')
            ->andReturn([
                'producto_id' => 881122,
                'modelo' => 'HIKVISION-CAM',
                'titulo' => 'Cámara HIKVISION 4MP',
                'marca' => 'HIKVISION',
                'total_existencia' => 4,
                'existencia' => ['HERMOSILLO' => 4],
                'precios' => ['precio_lista' => 1100.00],
            ]);
        $this->app->instance(SyscomApiService::class, $syscomMock);

        $resp = $this->actingAs($this->adminUser)
            ->post(route('syscom.meli.import_search'), ['q' => 'HIKVISION']);

        $resp->assertRedirect(route('syscom.meli.index', ['q' => 'HIKVISION']));
        $resp->assertSessionHas('ok');
        $this->assertDatabaseHas('syscom_products', [
            'syscom_producto_id' => 881122,
            'modelo' => 'HIKVISION-CAM',
        ]);

        // 2) En búsqueda local (SyscomMeliController::index), un modelo exclusivamente numérico
        //    coincide tanto por modelo LIKE '%5001%' como por syscom_producto_id = 5001.
        $numericModelProduct = new SyscomProduct();
        $numericModelProduct->forceFill([
            'syscom_producto_id' => 990001,
            'modelo' => '5001',
            'titulo' => 'Soporte Modelo 5001',
            'stock_hermosillo' => 3,
        ])->save();

        $matched = SyscomProduct::query()
            ->where(function ($w): void {
                $q = '5001';
                $w->where('titulo', 'like', "%{$q}%")
                    ->orWhere('modelo', 'like', "%{$q}%")
                    ->orWhere('marca', 'like', "%{$q}%");
                if (ctype_digit($q)) {
                    $w->orWhere('syscom_producto_id', (int) $q);
                }
            })
            ->pluck('syscom_producto_id')
            ->all();

        $this->assertContains(990001, $matched);
    }
}
