<?php

namespace Tests\Feature;

use App\Services\Admin\Secciones\ClientesSeccion;
use App\Services\Admin\Secciones\ConfiguracionSeccion;
use App\Services\Admin\Secciones\DeliverySeccion;
use App\Services\Admin\Secciones\PromocionesSeccion;
use App\Services\Atencion\ConversacionService;
use App\Services\Catalogo\CatalogoService;
use App\Services\Cocina\CocinaService;
use App\Services\Compartido\IdentidadService;
use App\Services\Despacho\DespachoService;
use App\Services\DocumentLookupService;
use App\Services\Identidad\UsuariosAdminService;
use App\Services\Integraciones\NotificacionColaService;
use App\Services\Pagos\PagoService;
use App\Services\Pedidos\PedidoService;
use App\Services\Personal\PersonalService;
use App\Services\Salon\SalonService;
use App\Support\Desego\Domain\Canal;
use App\Support\Desego\Domain\EstadoPreparacion;
use App\Support\Desego\Domain\EstadoUsuario;
use App\Support\Desego\Domain\Rol;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Concerns\CreatesRestaurantDatabase;
use Tests\TestCase;

class AuditoriaSeguridadLogicaFixesTest extends TestCase
{
    use CreatesRestaurantDatabase;

    public function test_api_v1_pedidos_impide_suplantacion_de_cliente_y_comanda_salon_sin_autorizacion(): void
    {
        $this->sembrarCatalogo();
        $varianteId = (int) DB::table('variantes_producto')->value('id');
        $clienteVictimaUsuarioId = $this->crearUsuario(Rol::Cliente, 'victima@desego.test', 'Cliente Victima');
        $clienteVictimaId = (int) DB::table('clientes')->where('usuario_id', $clienteVictimaUsuarioId)->value('id');

        // Un llamador anónimo no puede atribuir un pedido a cliente_id de otro usuario
        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/pedidos', [
                'canal' => 'web',
                'modalidad' => 'recojo',
                'cliente_id' => $clienteVictimaId,
                'items' => [['variante_id' => $varianteId, 'cantidad' => 1]],
            ])
            ->assertStatus(422);

        // Un llamador anónimo no puede inyectar pedidos en una sesión de salón abierta
        $admin = app(IdentidadService::class)->cargarActor($this->administradorId);
        $mesaId = (int) DB::table('mesas')->value('id');
        $apertura = app(SalonService::class)->abrirSesionMesa($mesaId, $admin);

        $this->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/pedidos', [
                'canal' => 'qr',
                'modalidad' => 'salon',
                'sesion_id' => $apertura['sesion_id'],
                'items' => [['variante_id' => $varianteId, 'cantidad' => 1]],
            ])
            ->assertStatus(403);
    }

    public function test_totales_cuenta_multiplica_opciones_por_cantidad_de_plato(): void
    {
        $this->sembrarCatalogo();
        $varianteId = (int) DB::table('variantes_producto')->where('activa', 1)->value('id');

        $opcionId = (int) DB::table('opciones_producto')->insertGetId([
            'nombre' => 'Extra Cancha',
            'precio_extra' => '5.00',
            'activa' => 1,
        ]);
        DB::table('variantes_opciones')->insert([
            'variante_id' => $varianteId,
            'opcion_id' => $opcionId,
            'cantidad_min' => 0,
            'cantidad_max' => 3,
        ]);

        $clienteUid = $this->crearUsuario(Rol::Cliente, 'opciones@desego.test', 'Cliente Opciones');
        $actor = app(IdentidadService::class)->cargarActor($clienteUid);

        $pedido = app(PedidoService::class)->crearPedidoMulticanal([
            'canal' => 'web',
            'modalidad' => 'recojo',
            'items' => [[
                'variante_id' => $varianteId,
                'cantidad' => 2,
                'opciones' => [['opcion_id' => $opcionId, 'cantidad' => 1]],
            ]],
        ], (string) Str::uuid(), $actor);

        $totales = app(PagoService::class)->totalesCuenta((int) $pedido['cuenta_id']);
        $this->assertSame($pedido['total'], $totales['total']);
    }

    public function test_rbac_impide_escalada_de_privilegios_y_desactiva_empleados_al_degradar(): void
    {
        $identidad = app(IdentidadService::class);
        $personal = app(PersonalService::class);
        $usuariosAdmin = app(UsuariosAdminService::class);

        $rrhhUid = $this->crearUsuario(Rol::ResponsablePersonal, 'rrhh@desego.test', 'Jefe RRHH');
        $actorRrhh = $identidad->cargarActor($rrhhUid);
        $adminEmpId = (int) DB::table('empleados')->where('usuario_id', $this->administradorId)->value('id');

        // ResponsablePersonal NO puede cambiar clave del administrador
        $this->expectException(HttpException::class);
        try {
            $personal->guardarEmpleado($actorRrhh, [
                'id' => $adminEmpId,
                'nombre' => 'Admin Hacked',
                'cargo' => 'Admin',
                'fecha_ingreso' => now()->toDateString(),
                'estado' => 'activo',
                'clave' => 'NuevaClaveHack#2026',
            ]);
        } finally {
            // Al degradar un mozo a solo cliente, su registro en empleados se inactiva
            $actorAdmin = $identidad->cargarActor($this->administradorId);
            $mozoUid = $this->crearUsuario(Rol::Mozo, 'exmozo@desego.test', 'Ex Mozo', 'ClaveSegura#2026');
            $rolClienteId = (int) DB::table('roles')->where('codigo', Rol::Cliente->value)->value('id');

            $usuariosAdmin->actualizarUsuario($actorAdmin, [
                'id' => $mozoUid,
                'nombre' => 'Ex Mozo',
                'correo' => 'exmozo@desego.test',
                'estado' => 'activo',
                'roles_ids' => [$rolClienteId],
            ]);

            $this->assertSame(
                EstadoUsuario::Inactivo->value,
                DB::table('empleados')->where('usuario_id', $mozoUid)->value('estado'),
            );
            $actorDegradado = $identidad->cargarActor($mozoUid);
            $this->assertFalse($actorDegradado->esPersonal());
        }
    }

    public function test_comprobante_delivery_no_falla_500_y_secciones_admin_soportan_acciones_ui(): void
    {
        $this->sembrarCatalogo();
        $identidad = app(IdentidadService::class);
        $actorAdmin = $identidad->cargarActor($this->administradorId);
        $varianteId = (int) DB::table('variantes_producto')->where('activa', 1)->value('id');
        $zonaId = (int) DB::table('zonas_reparto')->where('activa', 1)->value('id');

        $clienteUid = $this->crearUsuario(Rol::Cliente, 'comprobante@desego.test', 'Cliente Delivery', 'ClaveSegura#2026');
        $actorCliente = $identidad->cargarActor($clienteUid);

        $pedido = app(PedidoService::class)->crearPedidoMulticanal([
            'canal' => 'web',
            'modalidad' => 'delivery',
            'zona_id' => $zonaId,
            'direccion' => 'Av. Principal 123, Huaycán',
            'items' => [['variante_id' => $varianteId, 'cantidad' => 1]],
        ], (string) Str::uuid(), $actorCliente);

        // Iniciar sesión web y abrir comprobante delivery (antes fallaba 500 por $delivery->delivery_fee)
        $this->post('/ingresar', [
            'email' => 'comprobante@desego.test',
            'password' => 'ClaveSegura#2026',
        ])->assertRedirect('/cuenta');

        $this->get('/cuenta/pedidos/'.$pedido['id'].'/comprobante')->assertOk();

        // PromocionesSeccion soporta toggle y delete
        $promoSeccion = app(PromocionesSeccion::class);
        $creada = $promoSeccion->ejecutar('create', [
            'codigo' => 'TESTFIX10',
            'nombre' => 'Promo Test Fix',
            'descuento_pct' => 10,
            'starts_at' => now('America/Lima')->subHour()->format('Y-m-d H:i:s'),
            'ends_at' => now('America/Lima')->addDays(5)->format('Y-m-d H:i:s'),
        ], $actorAdmin);
        $toggleRes = $promoSeccion->ejecutar('toggle', ['id' => $creada['id']], $actorAdmin);
        $this->assertFalse($toggleRes['activa']);

        // ClientesSeccion soporta customer.delete sin exigir nombre
        $clienteId = (int) DB::table('clientes')->where('usuario_id', $clienteUid)->value('id');
        $clientesSeccion = app(ClientesSeccion::class);
        $clientesSeccion->ejecutar('customer.delete', ['id' => $clienteId], $actorAdmin);
        $this->assertSame('inactivo', DB::table('clientes')->where('id', $clienteId)->value('estado'));

        // DeliverySeccion::liquidar no lanza TypeError
        $despachoId = (int) DB::table('despachos')->where('pedido_id', $pedido['id'])->value('id');
        $repartidorId = (int) DB::table('empleados')->where('estado', 'activo')->value('id');
        app(PedidoService::class)->cambiarEstadoPedido((int) $pedido['id'], 'confirmado', $actorAdmin);
        app(PedidoService::class)->cambiarEstadoPedido((int) $pedido['id'], 'en_preparacion', $actorAdmin);
        DB::table('preparaciones')
            ->whereIn('detalle_id', DB::table('detalles_pedido')->where('pedido_id', $pedido['id'])->pluck('id'))
            ->update(['estado' => 'lista']);
        app(PedidoService::class)->cambiarEstadoPedido((int) $pedido['id'], 'listo', $actorAdmin);
        $despachoSvc = app(DespachoService::class);
        $despachoSvc->empaquetar($despachoId, $actorAdmin);
        $despachoSvc->salirARuta($despachoId, $repartidorId, $actorAdmin);
        $despachoSvc->confirmarEntrega($despachoId, $actorAdmin);

        $deliverySeccion = app(DeliverySeccion::class);
        $liq = $deliverySeccion->ejecutar('liquidar', [
            'id' => $despachoId,
            'monto' => $pedido['total'],
        ], $actorAdmin);
        $this->assertSame($despachoId, $liq['despacho_id']);
        $this->assertIsArray($deliverySeccion->datos(Request::create('/admin/seccion/delivery'), $actorAdmin));
    }

    public function test_seguridad_y_logica_ola_dos_funcionan_correctamente(): void
    {
        // 1. Consulta de documento exige autenticación
        $this->getJson('/consulta-documento?type=DNI&number=12345678')->assertUnauthorized();
        $this->getJson('/api/mobile/document-lookup?type=DNI&number=12345678')->assertUnauthorized();

        // 2. WhatsApp usa verify_token y webhook_secret independientes de DESEGO_WEBHOOK_SECRET
        config([
            'desego.integration_environment.DESEGO_WEBHOOK_SECRET' => 'niubiz-only-secret',
            'services.whatsapp.verify_token' => 'wa-verify-2026',
            'services.whatsapp.webhook_secret' => 'wa-hmac-2026',
        ]);
        $this->get('/api/v1/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=niubiz-only-secret&hub.challenge=abc123')
            ->assertForbidden();
        $this->get('/api/v1/webhooks/whatsapp?hub.mode=subscribe&hub.verify_token=wa-verify-2026&hub.challenge=abc123')
            ->assertOk()
            ->assertSee('abc123');

        // 3. OTP obligatorio cuando se activa DESEGO_REQUIRE_RESERVATION_OTP
        config(['services.whatsapp.require_reservation_otp' => true]);
        $fecha = now('America/Lima')->addDay()->toDateString();
        $this->postJson('/api/reservas/crear-bloqueo', [
            'customer_name' => 'Visitante sin OTP',
            'phone' => '987654321',
            'people' => 2,
            'date' => $fecha,
            'time' => '13:00',
        ])->assertStatus(422);
        config(['services.whatsapp.require_reservation_otp' => false]);

        // 4. Exportación CSV de auditoría protegida y funcional para admin
        $this->get('/admin/auditoria/exportar')->assertRedirect('/admin');
        $this->post('/admin', ['email' => 'admin@desego.test', 'password' => 'ClaveSegura#2026'])->assertRedirect('/admin');
        $csvRes = $this->get('/admin/auditoria/exportar')->assertOk();
        $this->assertStringContainsString('text/csv', (string) $csvRes->headers->get('Content-Type'));

        // 5. CatalogoService::guardarProducto preserva tipo y estacion_id al actualizar sin enviarlos
        $this->sembrarCatalogo();
        $adminUid = (int) DB::table('usuarios')->where('correo', 'admin@desego.test')->value('id');
        $actorAdmin = app(IdentidadService::class)->cargarActor($adminUid);
        $this->assertNotNull($actorAdmin);

        $catId = (int) DB::table('categorias_producto')->value('id');
        $estacionId = (int) DB::table('estaciones_preparacion')->insertGetId([
            'nombre' => 'Barra fría',
            'activa' => 1,
        ]);
        $productoId = (int) DB::table('productos')->insertGetId([
            'categoria_id' => $catId,
            'estacion_id' => $estacionId,
            'nombre' => 'Chicha Morada Jarra',
            'descripcion' => 'Bebida artesanal',
            'activo' => 1,
            'tipo' => 'bebida',
            'disponible' => 1,
        ]);

        app(CatalogoService::class)->guardarProducto([
            'id' => $productoId,
            'category_id' => $catId,
            'name' => 'Chicha Morada Jarra 1L',
            'price' => 18.00,
        ], $actorAdmin);

        $actualizado = DB::table('productos')->where('id', $productoId)->first();
        $this->assertSame('bebida', $actualizado->tipo);
        $this->assertSame($estacionId, (int) $actualizado->estacion_id);

        // 6. ConfiguracionSeccion persiste toggles comerciales y hold_duration_minutes
        $configSeccion = app(ConfiguracionSeccion::class);
        $configSeccion->ejecutar('update_commercial_settings', [
            'delivery_enabled' => false,
            'pickup_enabled' => true,
            'payment_methods_text' => 'Efectivo, Yape',
        ], $actorAdmin);
        $datosConfig = $configSeccion->datos(Request::create('/admin/seccion/configuracion'), $actorAdmin);
        $this->assertFalse($datosConfig['commercial']['delivery_enabled']);
        $this->assertSame(['Efectivo', 'Yape'], $datosConfig['commercial']['payment_methods']);
    }

    public function test_whatsapp_meta_cloud_y_normalizacion_telefono_peruano(): void
    {
        config([
            'services.whatsapp.token' => 'wa-meta-token-test',
            'services.whatsapp.endpoint' => 'https://graph.facebook.com/v27.0/1313331065190587/messages',
            'services.whatsapp.webhook_secret' => 'meta-app-secret',
            'services.whatsapp.verify_token' => 'verify-desego-wa',
        ]);

        Http::fake([
            'https://graph.facebook.com/*' => Http::response([
                'messaging_product' => 'whatsapp',
                'messages' => [['id' => 'wamid.HBgLNTE5ODc2NTQzMjEVAgARGBI=']],
            ], 200),
        ]);

        $cola = app(NotificacionColaService::class);
        $notifId = $cola->encolar([
            'canal' => Canal::Whatsapp->value,
            'tipo' => 'reserva_confirmada',
            'destinatario' => '+51 987 654 321',
        ], 'Tu reserva en DESEGO fue confirmada.');

        $notifSinCodigoId = $cola->encolar([
            'canal' => Canal::Whatsapp->value,
            'tipo' => 'reserva_confirmada',
            'destinatario' => '987654322',
        ], 'Recordatorio de reserva DESEGO.');

        $resumen = $cola->procesarPendientes(10);
        $this->assertSame(2, $resumen['enviadas']);
        $this->assertSame(0, $resumen['fallidas']);

        Http::assertSent(function ($req): bool {
            return $req->url() === 'https://graph.facebook.com/v27.0/1313331065190587/messages'
                && ($req['to'] ?? null) === '51987654321'
                && $req->hasHeader('Authorization', 'Bearer wa-meta-token-test');
        });
        Http::assertSent(function ($req): bool {
            return ($req['to'] ?? null) === '51987654322';
        });

        $this->assertSame('enviada', DB::table('notificaciones')->where('id', $notifId)->value('estado'));
        $this->assertSame('enviada', DB::table('notificaciones')->where('id', $notifSinCodigoId)->value('estado'));
    }

    public function test_document_lookup_prioriza_apiperu_dev_y_descarta_success_false(): void
    {
        Cache::forget('document_lookup:dni:72345678');
        Cache::forget('document_lookup:dni:72345679');
        config([
            'services.apiperu.token' => str_repeat('a', 64),
            'services.apiperu.document_url' => 'https://apiperu.dev/api',
        ]);

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            if ($request->url() === 'https://apiperu.dev/api/dni' && ($request['dni'] ?? null) === '72345678') {
                return Http::response([
                    'success' => true,
                    'data' => [
                        'nombres' => 'MARIA ELENA',
                        'apellido_paterno' => 'QUISPE',
                        'apellido_materno' => 'FLORES',
                        'nombre_completo' => 'MARIA ELENA QUISPE FLORES',
                    ],
                ], 200);
            }

            if ($request->url() === 'https://apiperu.dev/api/dni' && ($request['dni'] ?? null) === '72345679') {
                return Http::response([
                    'success' => false,
                    'data' => ['nombres' => 'NO_VALIDO'],
                ], 200);
            }

            return Http::response([], 404);
        });

        $resultado = app(DocumentLookupService::class)->lookup('DNI', '72345678');
        $this->assertTrue($resultado['success']);
        $this->assertSame('MARIA ELENA QUISPE FLORES', $resultado['data']['nombre_completo']);

        $fallido = app(DocumentLookupService::class)->lookup('DNI', '72345679');
        $this->assertFalse($fallido['success']);
    }

    public function test_consulta_ruc_usa_el_proveedor_configurado_con_token_hexadecimal(): void
    {
        Cache::forget('document_lookup:ruc:20123456789');
        config([
            'services.apiperu.token' => str_repeat('a', 64),
            'services.apiperu.document_url' => 'https://api.apis.net.pe/v2',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.apis.net.pe/v2/sunat/ruc*' => Http::response([
                'razonSocial' => 'EMPRESA DE PRUEBA',
                'direccion' => 'LIMA',
            ]),
        ]);

        $resultado = app(DocumentLookupService::class)->lookup('RUC', '20123456789');

        $this->assertTrue($resultado['success']);
        $this->assertSame('EMPRESA DE PRUEBA', $resultado['data']['nombre_o_razon_social']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.apis.net.pe/v2/sunat/ruc?numero=20123456789'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('a', 64)));
    }

    public function test_consulta_ruc_no_envia_credencial_a_otro_proveedor_si_recibe_401(): void
    {
        Cache::forget('document_lookup:ruc:20123456780');
        config([
            'services.apiperu.token' => str_repeat('a', 64),
            'services.apiperu.document_url' => 'https://api.apis.net.pe/v2',
        ]);
        Http::preventStrayRequests();
        Http::fake([
            'https://api.apis.net.pe/v2/sunat/ruc*' => Http::response([], 401),
        ]);

        $resultado = app(DocumentLookupService::class)->lookup('RUC', '20123456780');

        $this->assertFalse($resultado['success']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.apis.net.pe/v2/sunat/ruc?numero=20123456780');
    }

    public function test_mozo_deliver_all_solo_entrega_platos_listos_y_ciclo_cierre_limpieza(): void
    {
        $this->sembrarCatalogo();
        $identidad = app(IdentidadService::class);
        $cocinaService = app(CocinaService::class);

        $this->crearUsuario(Rol::Mozo, 'mozo-flujo@desego.test', 'Mozo Flujo', 'ClaveSegura#2026');
        $cocinaUid = $this->crearUsuario(Rol::CocinaBarra, 'cocina-flujo@desego.test', 'Cocina Flujo', 'ClaveSegura#2026');
        $this->crearUsuario(Rol::Limpieza, 'limpieza-flujo@desego.test', 'Limpieza Flujo', 'ClaveSegura#2026');

        $actorCocina = $identidad->cargarActor($cocinaUid);
        $this->assertNotNull($actorCocina);

        $mesaId = (int) DB::table('mesas')->orderBy('id')->value('id');
        $varianteId = (int) DB::table('variantes_producto')->where('activa', 1)->orderBy('id')->value('id');

        // Mozo abre mesa y registra dos comandas (2 preparaciones independientes)
        $this->post('/admin', ['email' => 'mozo-flujo@desego.test', 'password' => 'ClaveSegura#2026'])
            ->assertRedirect('/admin');

        $apertura = $this->postJson('/api/mobile/dining/actions', [
            'action' => 'open_table',
            'table_id' => $mesaId,
        ])->assertOk()->json();
        $sesionId = (int) $apertura['sesion_id'];

        $this->postJson('/api/mobile/dining/actions', [
            'action' => 'quick_order',
            'table_id' => $mesaId,
            'session_id' => $sesionId,
            'items' => [['variante_id' => $varianteId, 'cantidad' => 1]],
        ])->assertOk();

        $this->postJson('/api/mobile/dining/actions', [
            'action' => 'quick_order',
            'table_id' => $mesaId,
            'session_id' => $sesionId,
            'items' => [['variante_id' => $varianteId, 'cantidad' => 1]],
        ])->assertOk();

        $prepIds = DB::table('preparaciones as pr')
            ->join('detalles_pedido as dp', 'dp.id', '=', 'pr.detalle_id')
            ->join('pedidos as p', 'p.id', '=', 'dp.pedido_id')
            ->join('cuentas as c', 'c.id', '=', 'p.cuenta_id')
            ->where('c.sesion_id', $sesionId)
            ->orderBy('pr.id')
            ->pluck('pr.id')
            ->all();
        $this->assertCount(2, $prepIds);

        // Cocina avanza solo la primera preparación a Lista; la segunda queda EnPreparacion
        foreach ([EstadoPreparacion::Aceptada, EstadoPreparacion::EnPreparacion, EstadoPreparacion::Lista] as $estado) {
            $cocinaService->actualizarEstadoPreparacion((int) $prepIds[0], $estado, $actorCocina);
        }
        $cocinaService->actualizarEstadoPreparacion((int) $prepIds[1], EstadoPreparacion::Aceptada, $actorCocina);
        $cocinaService->actualizarEstadoPreparacion((int) $prepIds[1], EstadoPreparacion::EnPreparacion, $actorCocina);

        // Mozo ejecuta deliver_all: entrega el plato Listo sin fallar 403 por el plato que sigue en cocina
        $this->postJson('/api/mobile/dining/actions', [
            'action' => 'deliver_all',
            'session_id' => $sesionId,
        ])->assertOk();

        $this->assertSame(EstadoPreparacion::Servida->value, DB::table('preparaciones')->where('id', $prepIds[0])->value('estado'));
        $this->assertSame(EstadoPreparacion::EnPreparacion->value, DB::table('preparaciones')->where('id', $prepIds[1])->value('estado'));

        // Si el mozo pulsa deliver_all cuando no hay platos listos, devuelve 409 claro (no 403)
        $this->postJson('/api/mobile/dining/actions', [
            'action' => 'deliver_all',
            'session_id' => $sesionId,
        ])->assertStatus(409);

        // Cocina termina el segundo plato, mozo lo entrega, administrador cobra y cierra mesa -> por_limpiar -> limpieza libera
        $cocinaService->actualizarEstadoPreparacion((int) $prepIds[1], EstadoPreparacion::Lista, $actorCocina);
        $this->postJson('/api/mobile/dining/actions', [
            'action' => 'deliver_all',
            'session_id' => $sesionId,
        ])->assertOk();

        $this->post('/salir')->assertRedirect();
        $this->post('/admin', ['email' => 'admin@desego.test', 'password' => 'ClaveSegura#2026'])
            ->assertRedirect('/admin');

        $this->postJson('/api/mobile/dining/actions', [
            'action' => 'pay',
            'table_id' => $mesaId,
            'session_id' => $sesionId,
            'method' => 'Efectivo',
            'close_session' => false,
        ])->assertOk();

        $this->postJson('/api/mobile/dining/actions', [
            'action' => 'close',
            'table_id' => $mesaId,
            'session_id' => $sesionId,
        ])->assertOk();
        $this->assertSame('por_limpiar', DB::table('mesas')->where('id', $mesaId)->value('estado'));

        // Limpieza libera la mesa por_limpiar -> libre
        $this->post('/salir')->assertRedirect();
        $this->post('/admin', ['email' => 'limpieza-flujo@desego.test', 'password' => 'ClaveSegura#2026'])
            ->assertRedirect('/admin');
        $this->get('/admin')->assertRedirect('/admin/seccion/salon');

        $this->postJson('/api/mobile/dining/actions', [
            'action' => 'clean',
            'table_id' => $mesaId,
        ])->assertOk();
        $this->assertSame('libre', DB::table('mesas')->where('id', $mesaId)->value('estado'));
    }

    public function test_bandeja_chatbot_diferencia_y_filtra_por_canal_web_y_whatsapp(): void
    {
        $conversaciones = app(ConversacionService::class);
        $peticionWeb = Request::create('/chatbot/mensaje', 'POST');
        $peticionWeb->setLaravelSession($this->app['session']->driver());
        $peticionWeb->session()->start();

        $resWeb = $conversaciones->procesarMensajeWeb($peticionWeb, null, 'Hola, ¿cuál es su horario?');
        $resWa = $conversaciones->procesarMensajeWhatsapp(null, '51987112233', 'Hola por WhatsApp', 'wamid.TEST001', 'Carlos Pérez');

        $this->assertSame(Canal::Web->value, $resWeb['canal']);
        $this->assertSame(Canal::Whatsapp->value, $resWa['canal']);

        $todas = $conversaciones->listarBandeja(Request::create('/admin/seccion/chatbot', 'GET'));
        $this->assertSame('all', $todas['filters']['canal']);
        $this->assertGreaterThanOrEqual(2, $todas['channel_counts']['all']);
        $this->assertGreaterThanOrEqual(1, $todas['channel_counts']['web']);
        $this->assertGreaterThanOrEqual(1, $todas['channel_counts']['whatsapp']);

        $soloWa = $conversaciones->listarBandeja(Request::create('/admin/seccion/chatbot', 'GET', ['canal' => 'whatsapp']));
        $this->assertSame('whatsapp', $soloWa['filters']['canal']);
        $this->assertNotEmpty($soloWa['conversations']['data']);
        foreach ($soloWa['conversations']['data'] as $row) {
            $this->assertSame('whatsapp', $row['canal']);
        }
        $waItem = collect($soloWa['conversations']['data'])->firstWhere('id', (string) $resWa['conversacion_id']);
        $this->assertNotNull($waItem);
        $this->assertSame('51987112233', $waItem['customer_phone']);

        $soloWeb = $conversaciones->listarBandeja(Request::create('/admin/seccion/chatbot', 'GET', ['canal' => 'web']));
        $this->assertSame('web', $soloWeb['filters']['canal']);
        foreach ($soloWeb['conversations']['data'] as $row) {
            $this->assertSame('web', $row['canal']);
        }

        $this->post('/admin', ['email' => 'admin@desego.test', 'password' => 'ClaveSegura#2026'])
            ->assertRedirect('/admin');
        $detalleWa = $this->getJson('/admin/chatbot/'.$resWa['conversacion_id'])->assertOk()->json();
        $this->assertSame('whatsapp', $detalleWa['conversation']['canal'] ?? null);
        $this->assertSame('51987112233', $detalleWa['conversation']['customer_phone'] ?? null);
    }
}
