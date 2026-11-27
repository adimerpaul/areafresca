<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Rescate de las facturas emitidas entre el 01/11/2026 y el 26/11/2026 que se
 * perdieron al borrar la base el 26/11/2026 a las 10:32.
 *
 * Fuente: reporte "Registro de Ventas" del SIAT, guardado en
 * database/data/siat-facturas-rescatadas.(csv|xlsx).
 *
 * Reglas:
 *  - El número de factura del SIAT ES el id de la venta (ElectronicInvoiceService usa
 *    numeroFactura = $sale->id), así que cada venta se inserta con su id original.
 *  - Se omiten las facturas cuyo CUF ya existe (las emitidas después de la restauración).
 *  - Si el id ya está ocupado o el número viene repetido en el reporte, la fila NO se
 *    inserta y queda en storage/logs/siat-rescate-conflictos.csv para revisarla a mano.
 *  - Fecha y hora: el día de la factura a las 01:00, para no mezclarse con los cierres del día.
 *  - Una sola línea de detalle "VENTA RESCATADA DE IMPUESTOS": el SIAT no da los productos.
 *  - No toca stock ni lotes.
 */
return new class extends Migration
{
    private const MARCA = 'RESCATADO DE IMPUESTOS (SIAT)';

    private const CODIGO_DETALLE = 'RESCATE-SIAT';

    public function up(): void
    {
        $archivo = collect(glob(database_path('data/siat-facturas-rescatadas.*')))->first();
        if (! $archivo) {
            if (app()->environment('testing')) {
                return;
            }
            throw new RuntimeException('Falta database/data/siat-facturas-rescatadas.csv (o .xlsx).');
        }

        $filas = $this->leer($archivo);
        $ahora = now()->format('Y-m-d H:i:s');
        $conflictos = [];
        $insertadas = 0;
        $omitidas = 0;
        $clientesNuevos = 0;

        DB::transaction(function () use ($filas, $ahora, &$conflictos, &$insertadas, &$omitidas, &$clientesNuevos) {
            $cufsExistentes = DB::table('ventas')->whereNotNull('cuf')->pluck('cuf')->flip();
            $idsExistentes = DB::table('ventas')->pluck('id')->flip();

            foreach ($filas as $f) {
                if (isset($cufsExistentes[$f['cuf']])) {
                    $omitidas++;

                    continue;
                }
                if (isset($idsExistentes[$f['numero']])) {
                    $conflictos[] = $f + ['motivo' => 'id ya ocupado'];

                    continue;
                }

                $clienteId = $this->cliente($f, $ahora, $clientesNuevos);
                $fecha = $f['fecha'].' 01:00:00';
                $anulada = $f['estado'] === 'ANULADA';

                DB::table('ventas')->insert([
                    'id' => $f['numero'],
                    'numero' => 'V-'.str_pad((string) $f['numero'], 8, '0', STR_PAD_LEFT),
                    'tipo_documento' => $this->tipoDocumento($f),
                    'numero_documento' => $f['nit'],
                    'complemento' => $f['complemento'] ?: null,
                    'cliente_nombre' => $f['nombre'],
                    'tipo_comprobante' => 'FACTURA',
                    'estado_siat' => $anulada ? 'ANULADA' : 'VALIDADA',
                    'online' => 1,
                    'cuf' => $f['cuf'],
                    'fecha_emision_siat' => $fecha,
                    'user_id' => null,
                    'cliente_id' => $clienteId,
                    'usuario_nombre' => 'RESCATE SIAT',
                    'subtotal' => $f['total'],
                    'descuento' => 0,
                    'total' => $f['total'],
                    'tipo_pago' => 'EFECTIVO',
                    'monto_efectivo' => $f['total'],
                    'monto_qr' => 0,
                    'estado' => $anulada ? 'ANULADA' : 'COMPLETADA',
                    'observacion' => self::MARCA.' el '.substr($ahora, 0, 10).'. Sin detalle de productos ni forma de pago real.',
                    'fecha' => $fecha,
                    'created_at' => $fecha,
                    'updated_at' => $ahora,
                ]);

                DB::table('venta_detalles')->insert([
                    'venta_id' => $f['numero'],
                    'producto_id' => null,
                    'codigo' => self::CODIGO_DETALLE,
                    'nombre' => 'VENTA RESCATADA DE IMPUESTOS (SIN DETALLE DE PRODUCTOS)',
                    'unidad' => 'UND',
                    'precio_compra' => 0,
                    'precio_venta' => $f['total'],
                    'cantidad' => 1,
                    'subtotal' => $f['total'],
                    'descuento' => 0,
                    'total' => $f['total'],
                    'created_at' => $fecha,
                    'updated_at' => $ahora,
                ]);

                $idsExistentes[$f['numero']] = true;
                $insertadas++;
            }

            // El número de factura sale del id: nunca volver a emitir un número ya usado ante el SIAT.
            // La última venta antes del borrado fue la 39666.
            $siguiente = max(39667, (int) DB::table('ventas')->max('id') + 1);
            if (DB::getDriverName() === 'mysql') {
                DB::statement('ALTER TABLE ventas AUTO_INCREMENT = '.$siguiente);
            }
        });

        if ($conflictos) {
            $out = fopen(storage_path('logs/siat-rescate-conflictos.csv'), 'w');
            fputcsv($out, array_keys($conflictos[0]));
            foreach ($conflictos as $c) {
                fputcsv($out, $c);
            }
            fclose($out);
        }

        error_log('[SIAT][RESCATE] '.json_encode(compact('insertadas', 'omitidas', 'clientesNuevos') + ['conflictos' => count($conflictos)]));
    }

    public function down(): void
    {
        DB::transaction(function () {
            $ids = DB::table('ventas')->where('observacion', 'like', self::MARCA.'%')->pluck('id');
            DB::table('venta_detalles')->whereIn('venta_id', $ids)->where('codigo', self::CODIGO_DETALLE)->delete();
            DB::table('ventas')->whereIn('id', $ids)->delete();
        });
    }

    /** @return array<int, array{numero:int, fecha:string, cuf:string, nit:string, complemento:string, nombre:string, total:float, estado:string}> */
    private function leer(string $archivo): array
    {
        $hoja = IOFactory::load($archivo)->getActiveSheet()->toArray(null, true, false, false);
        $encabezado = array_map(fn ($h) => mb_strtoupper(trim((string) $h)), array_shift($hoja));
        $col = fn (string $nombre) => array_search($nombre, $encabezado, true);

        $idx = [
            'fecha' => $col('FECHA DE LA FACTURA'),
            'numero' => $col('Nº DE LA FACTURA'),
            'cuf' => $col('CODIGO DE AUTORIZACIÓN'),
            'nit' => $col('NIT / CI CLIENTE'),
            'complemento' => $col('COMPLEMENTO'),
            'nombre' => $col('NOMBRE O RAZON SOCIAL'),
            'total' => $col('IMPORTE TOTAL DE LA VENTA'),
            'estado' => $col('ESTADO'),
        ];
        if (in_array(false, $idx, true)) {
            throw new RuntimeException('Columnas no encontradas: '.implode(', ', array_keys($idx, false, true)));
        }

        $filas = [];
        foreach ($hoja as $r) {
            if (trim((string) ($r[$idx['cuf']] ?? '')) === '') {
                continue;
            }
            $fecha = $r[$idx['fecha']];
            $fecha = is_numeric($fecha)
                ? \PhpOffice\PhpSpreadsheet\Shared\Date::excelToDateTimeObject($fecha)->format('Y-m-d')
                : DateTime::createFromFormat('d/m/Y', trim($fecha))->format('Y-m-d');

            $filas[] = [
                'numero' => (int) $r[$idx['numero']],
                'fecha' => $fecha,
                'cuf' => trim((string) $r[$idx['cuf']]),
                'nit' => trim((string) $r[$idx['nit']]),
                'complemento' => trim((string) $r[$idx['complemento']]),
                'nombre' => preg_replace('/\s+/', ' ', trim((string) $r[$idx['nombre']])),
                'total' => round((float) str_replace(',', '.', (string) $r[$idx['total']]), 2),
                'estado' => mb_strtoupper(trim((string) $r[$idx['estado']])),
            ];
        }

        // Primero las válidas: si un número viene repetido, gana la factura VALIDA.
        usort($filas, fn ($a, $b) => [$a['estado'] === 'ANULADA', $a['numero']] <=> [$b['estado'] === 'ANULADA', $b['numero']]);

        return $filas;
    }

    private function tipoDocumento(array $f): string
    {
        return preg_match('/S\.?R\.?L|S\.A\.|LTDA|FUNDACION|GOBIERNO|EMPRESA|COOPERATIVA|ASOCIACION|COLEGIO|UNIVERSIDAD|BANCO|LABORATORIO|HOTEL|SEGURO|INSTITUTO|CLUB|U\.T\.O/i', $f['nombre'])
            ? 'NIT' : 'CI';
    }

    private function cliente(array $f, string $ahora, int &$nuevos): ?int
    {
        if ($f['nit'] === '' || $f['nit'] === '0') {
            return null;
        }

        $existente = DB::table('clientes')->where('numero_documento', $f['nit'])
            ->orderByRaw('(COALESCE(complemento, "") = ?) DESC', [$f['complemento']])
            ->value('id');
        if ($existente) {
            return $existente;
        }

        $nuevos++;

        return DB::table('clientes')->insertGetId([
            'tipo_documento' => $this->tipoDocumento($f),
            'numero_documento' => $f['nit'],
            'complemento' => $f['complemento'] ?: null,
            'nombre' => $f['nombre'],
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);
    }
};
