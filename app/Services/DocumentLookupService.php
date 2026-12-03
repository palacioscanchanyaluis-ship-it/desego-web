<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class DocumentLookupService
{
    /**
     * Consulta un DNI (8 dígitos) o RUC (11 dígitos) en RENIEC / SUNAT con múltiples proveedores y fallback.
     *
     * @return array{success: bool, message?: string, data?: array<string, string>}
     */
    public function lookup(string $type, string $number): array
    {
        $type = strtoupper(trim($type));
        $number = trim($number);

        if (! in_array($type, ['DNI', 'RUC'], true) || ! preg_match($type === 'DNI' ? '/^\d{8}$/' : '/^\d{11}$/', $number)) {
            return [
                'success' => false,
                'message' => $type === 'DNI' ? 'El DNI debe tener exactamente 8 dígitos numéricos.' : 'El RUC debe tener exactamente 11 dígitos numéricos.',
            ];
        }

        $cacheKey = 'document_lookup:'.strtolower($type).':'.$number;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $remoteResult = $this->queryRemoteProviders($type, $number);
        if ($remoteResult !== null) {
            Cache::put($cacheKey, $remoteResult, now()->addHours(24));

            return $remoteResult;
        }

        return [
            'success' => false,
            'message' => 'No se pudo verificar el documento. Puedes ingresar los datos manualmente.',
        ];
    }

    /**
     * Consulta proveedores HTTP para DNI o RUC.
     *
     * @return array{success: bool, message?: string, data?: array<string, string>}|null
     */
    protected function queryRemoteProviders(string $type, string $number): ?array
    {
        $token = trim((string) config('services.apiperu.token', ''));
        $configuredBaseUrl = rtrim(trim((string) config('services.apiperu.document_url', '')), '/');
        $host = strtolower((string) parse_url($configuredBaseUrl, PHP_URL_HOST));

        if ($configuredBaseUrl === '' || $token === '') {
            return null;
        }

        if (in_array($host, ['apiperu.dev', 'api.apiperu.dev'], true)) {
            $docKey = $type === 'DNI' ? 'dni' : 'ruc';
            $attempt = [
                'method' => 'POST',
                'url' => $configuredBaseUrl.'/'.$docKey,
                'body' => [$docKey => $number],
            ];
        } else {
            $path = $type === 'DNI' ? '/reniec/dni' : '/sunat/ruc';
            $attempt = [
                'method' => 'GET',
                'url' => $configuredBaseUrl.$path.'?numero='.$number,
            ];
        }
        try {
            $client = Http::acceptJson()->withToken($token)->connectTimeout(4)->timeout(8);

            $response = ($attempt['method'] ?? 'GET') === 'POST'
                ? $client->post($attempt['url'], $attempt['body'] ?? [])
                : $client->get($attempt['url']);

            if (! $response->successful()) {
                Log::warning('Consulta de documento rechazada por el proveedor', [
                    'host' => $host,
                    'status' => $response->status(),
                ]);

                return null;
            }

            $payload = $response->json();
            if (! is_array($payload)) {
                return null;
            }

            if (array_key_exists('success', $payload) && $payload['success'] === false) {
                return null;
            }

            // Normalizar respuesta
            $data = $payload['data'] ?? $payload;
            if (! is_array($data) || empty($data)) {
                return null;
            }

            if ($type === 'DNI') {
                $names = trim((string) ($data['nombres'] ?? $data['nombre'] ?? ''));
                $paterno = trim((string) ($data['apellidoPaterno'] ?? $data['apellido_paterno'] ?? ''));
                $materno = trim((string) ($data['apellidoMaterno'] ?? $data['apellido_materno'] ?? ''));
                $fullName = trim((string) ($data['nombre_completo'] ?? $data['nombre'] ?? "{$names} {$paterno} {$materno}"));

                if ($names !== '' || $fullName !== '') {
                    return [
                        'success' => true,
                        'data' => [
                            'nombres' => $names ?: $fullName,
                            'apellido_paterno' => $paterno,
                            'apellido_materno' => $materno,
                            'nombre_completo' => $fullName ?: trim("{$names} {$paterno} {$materno}"),
                            'document_number' => $number,
                            'document_type' => 'DNI',
                        ],
                    ];
                }
            } else {
                $businessName = trim((string) ($data['razonSocial'] ?? $data['nombre'] ?? $data['nombre_o_razon_social'] ?? ''));
                $address = trim((string) ($data['direccion'] ?? $data['direccion_completa'] ?? ''));

                if ($businessName !== '') {
                    return [
                        'success' => true,
                        'data' => [
                            'nombre_o_razon_social' => $businessName,
                            'direccion_completa' => $address,
                            'estado' => (string) ($data['estado'] ?? 'ACTIVO'),
                            'condicion' => (string) ($data['condicion'] ?? 'HABIDO'),
                            'document_number' => $number,
                            'document_type' => 'RUC',
                        ],
                    ];
                }
            }
        } catch (\Throwable $exception) {
            Log::debug('Fallo consulta documento en endpoint', [
                'host' => $host,
                'exception' => $exception::class,
            ]);
        }

        return null;
    }
}
