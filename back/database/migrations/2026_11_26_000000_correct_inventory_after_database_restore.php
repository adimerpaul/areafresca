<?php

use App\Services\ProductCategoryClassifier;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Corrige stock y precios de los productos después de restaurar la base de datos.
 *
 * Fuente: reporte de saldos (Cod. Producto, Producto, Fecha Reg., Saldo,
 * Pre.Compra, Pre.Venta) pasado a database/data/inventario-correccion-2026-11-26.csv
 * (715 productos, TOTAL GENERAL Bs 243.938,43; SHA-256
 * 3e3c309ba25a4c3cf4ae0d927957897c379e285107b66d2b6c22691f44730d30).
 *
 * No borra ventas, compras ni lotes. El ajuste se registra como un almacén
 * APLICADO, igual que "Actualizar productos" de un conteo físico:
 *  - stock_inicial pasa a ser el saldo del reporte (vacío = 0);
 *  - los lotes se cuadran contra ese saldo: si sobra se consume FIFO por
 *    vencimiento (queda en almacen_detalle_lotes), si falta se crea un lote
 *    del almacén sin vencimiento;
 *  - nombre, precio_venta / precio_1 y precio_compra (si viene) se toman del
 *    reporte; precio_2 y precio_3 se reescalan con la misma proporción que
 *    tenían respecto al precio_1 anterior;
 *  - los códigos que no existen se crean.
 * Los productos que no figuran en el reporte no se tocan.
 */
return new class extends Migration
{
    private const SOURCE = 'data/inventario-correccion-2026-11-26.csv';

    private const EXPECTED_ROWS = 715;

    private const EXPECTED_TOTAL = 243938.43;

    private const USER_NAME = 'SISTEMA (corrección de inventario)';

    public function up(): void
    {
        $rows = $this->readInventory();

        $created = DB::transaction(function () use ($rows) {
            $now = now();
            $almacenId = DB::table('almacenes')->insertGetId([
                'user_id' => null,
                'usuario_nombre' => self::USER_NAME,
                'descripcion' => 'Corrección de inventario tras restaurar la base de datos',
                'estado' => 'APLICADO',
                'observacion' => 'Saldos y precios cargados desde '.self::SOURCE.' por migración.',
                'total_cantidad' => 0,
                'total_costo' => 0,
                'fecha' => $now,
                'fecha_aplicado' => $now,
                'aplicado_por' => null,
                'aplicado_por_nombre' => self::USER_NAME,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            DB::table('almacenes')->where('id', $almacenId)
                ->update(['numero' => 'A-'.str_pad((string) $almacenId, 8, '0', STR_PAD_LEFT)]);

            $created = [];
            $totalQuantity = 0.0;
            $totalCost = 0.0;

            foreach ($rows as $row) {
                $product = DB::table('productos')
                    ->where('codigo', $row['codigo'])
                    ->orWhere('codigo_barras', $row['codigo'])
                    ->orderByRaw('codigo = ? desc', [$row['codigo']])
                    ->lockForUpdate()
                    ->first();

                if (! $product) {
                    $id = DB::table('productos')->insertGetId([
                        'codigo' => $row['codigo'],
                        'codigo_barras' => $row['codigo'],
                        'nombre' => $row['nombre'],
                        'fecha_registro' => $row['fecha_registro'] ?? $now->toDateString(),
                        'stock_inicial' => 0,
                        'precio_compra' => $row['precio_compra'] ?? 0,
                        'precio_venta' => $row['precio_venta'],
                        'precio_1' => $row['precio_venta'],
                        'precio_2' => 0,
                        'precio_3' => 0,
                        'precio_4' => null,
                        'categoria' => null,
                        'categoria_id' => null,
                        'unidad' => $this->unitFor($row['codigo']),
                        'foto' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $created[] = $id;
                    $product = DB::table('productos')->where('id', $id)->first();
                } else {
                    DB::table('productos')->where('id', $product->id)->update(
                        $this->priceUpdate($product, $row) + [
                            'nombre' => $row['nombre'],
                            'fecha_registro' => $row['fecha_registro'] ?? $product->fecha_registro,
                            'deleted_at' => null,
                            'updated_at' => $now,
                        ]
                    );
                }

                $before = round((float) $product->stock_inicial, 3);
                $counted = $row['stock'];
                $purchasePrice = $row['precio_compra'] ?? (float) $product->precio_compra;
                $lineTotal = round($counted * $purchasePrice, 2);

                $detailId = DB::table('almacen_detalles')->insertGetId([
                    'almacen_id' => $almacenId,
                    'producto_id' => $product->id,
                    'user_id' => null,
                    'usuario_nombre' => self::USER_NAME,
                    'codigo' => $row['codigo'],
                    'nombre' => $row['nombre'],
                    'unidad' => $product->unidad ?: 'UND',
                    'foto' => $product->foto,
                    'stock_sistema' => $before,
                    'cantidad' => $counted,
                    'stock_anterior' => $before,
                    'stock_nuevo' => $counted,
                    'diferencia' => round($counted - $before, 3),
                    'precio_compra' => $purchasePrice,
                    'total' => $lineTotal,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                $this->alignLots($detailId, $product->id, $counted);

                DB::table('productos')->where('id', $product->id)
                    ->update(['stock_inicial' => $counted, 'updated_at' => $now]);

                $totalQuantity += $counted;
                $totalCost += $lineTotal;
            }

            DB::table('almacenes')->where('id', $almacenId)->update([
                'total_cantidad' => round($totalQuantity, 3),
                'total_costo' => round($totalCost, 2),
            ]);

            return $created;
        });

        $this->classify($created);
    }

    /**
     * Para deshacer el ajuste de stock se anula el almacén desde la pantalla de
     * Almacén (repone los lotes y el stock anterior). Los precios y nombres
     * anteriores no se guardan, así que no se revierten.
     */
    public function down(): void
    {
        //
    }

    /** Deja la suma de lotes disponibles igual al saldo contado. */
    private function alignLots(int $detailId, int $productId, float $counted): void
    {
        $lots = DB::table('lotes')
            ->where('producto_id', $productId)
            ->where('cantidad_disponible', '>', 0)
            ->orderByRaw('fecha_vencimiento IS NULL')
            ->orderBy('fecha_vencimiento')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        $difference = round($counted - (float) $lots->sum('cantidad_disponible'), 3);

        if ($difference > 0.0001) {
            DB::table('lotes')->insert([
                'producto_id' => $productId,
                'compra_detalle_id' => null,
                'almacen_detalle_id' => $detailId,
                'lote' => null,
                'fecha_vencimiento' => null,
                'cantidad_inicial' => $difference,
                'cantidad_disponible' => $difference,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            return;
        }

        $remaining = abs($difference);
        foreach ($lots as $lot) {
            if ($remaining <= 0.0001) {
                break;
            }
            $taken = round(min($remaining, (float) $lot->cantidad_disponible), 3);
            DB::table('lotes')->where('id', $lot->id)->decrement('cantidad_disponible', $taken);
            DB::table('almacen_detalle_lotes')->insert([
                'almacen_detalle_id' => $detailId,
                'lote_id' => $lot->id,
                'cantidad' => $taken,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $remaining = round($remaining - $taken, 3);
        }
    }

    /** precio_2 / precio_3 conservan su proporción respecto al precio_1. */
    private function priceUpdate(object $product, array $row): array
    {
        $oldFirst = (float) $product->precio_1;
        $newFirst = $row['precio_venta'];
        $scale = fn ($value) => $oldFirst > 0
            ? round((float) $value * $newFirst / $oldFirst, 2)
            : (float) $value;

        $update = [
            'precio_venta' => $newFirst,
            'precio_1' => $newFirst,
        ];
        if (abs($oldFirst - $newFirst) > 0.004) {
            $update['precio_2'] = $scale($product->precio_2);
            $update['precio_3'] = $scale($product->precio_3);
        }
        if ($row['precio_compra'] !== null) {
            $update['precio_compra'] = $row['precio_compra'];
        }

        return $update;
    }

    /** Sólo se clasifican los productos nuevos: no se pisan categorías puestas a mano. */
    private function classify(array $productIds): void
    {
        if ($productIds === []) {
            return;
        }

        $classifier = app(ProductCategoryClassifier::class);
        foreach (DB::table('productos')->whereIn('id', $productIds)->get() as $product) {
            $category = $classifier->classify($product->nombre);
            DB::table('productos')->where('id', $product->id)->update([
                'categoria' => $category,
                'categoria_id' => DB::table('categorias')->where('nombre', $category)->whereNull('deleted_at')->value('id'),
            ]);
        }
    }

    /** @return list<array<string, mixed>> */
    private function readInventory(): array
    {
        $path = database_path(self::SOURCE);
        if (! is_file($path)) {
            throw new RuntimeException("No se encontró el inventario en {$path}");
        }

        $handle = fopen($path, 'r');
        $header = fgetcsv($handle);
        $header[0] = preg_replace('/^\x{FEFF}/u', '', (string) ($header[0] ?? ''));
        if ($header !== ['codigo', 'nombre', 'fecha_registro', 'stock', 'precio_compra', 'precio_venta']) {
            fclose($handle);
            throw new RuntimeException('El inventario no tiene las columnas esperadas.');
        }

        $rows = [];
        $seen = [];
        $total = 0.0;
        $line = 1;
        while (($row = fgetcsv($handle)) !== false) {
            $line++;
            [$code, $name, $date, $stock, $purchasePrice, $salePrice] = array_map('trim', $row + array_fill(0, 6, ''));
            $name = preg_replace('/\s+/u', ' ', $name);
            if ($code === '' && $name === '') {
                continue;
            }
            if ($code === '' || $name === '' || isset($seen[$code])) {
                fclose($handle);
                throw new RuntimeException("Línea {$line}: código vacío, nombre vacío o código duplicado.");
            }
            foreach (['stock' => $stock, 'precio_compra' => $purchasePrice, 'precio_venta' => $salePrice] as $field => $value) {
                if ($value !== '' && (! is_numeric($value) || (float) $value < 0)) {
                    fclose($handle);
                    throw new RuntimeException("Línea {$line}: {$field} no es un número válido.");
                }
            }
            if ($salePrice === '') {
                fclose($handle);
                throw new RuntimeException("Línea {$line}: falta el precio de venta.");
            }
            if ($date !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                fclose($handle);
                throw new RuntimeException("Línea {$line}: fecha de registro inválida.");
            }

            $seen[$code] = true;
            $rows[] = [
                'codigo' => $code,
                'nombre' => mb_strtoupper($name),
                'fecha_registro' => $date === '' ? null : $date,
                'stock' => $stock === '' ? 0.0 : round((float) $stock, 3),
                'precio_compra' => $purchasePrice === '' ? null : round((float) $purchasePrice, 2),
                'precio_venta' => round((float) $salePrice, 2),
            ];
            $total += ($stock === '' ? 0 : (float) $stock) * ($purchasePrice === '' ? 0 : (float) $purchasePrice);
        }
        fclose($handle);

        if (count($rows) !== self::EXPECTED_ROWS) {
            throw new RuntimeException('El inventario debe contener exactamente '.self::EXPECTED_ROWS.' productos.');
        }
        if (abs(round($total, 2) - self::EXPECTED_TOTAL) > 0.05) {
            throw new RuntimeException('El total valorizado del inventario no coincide con el reporte.');
        }

        return $rows;
    }

    private function unitFor(string $code): string
    {
        return strlen($code) <= 7 && (str_starts_with($code, '21') || str_starts_with($code, '22')) ? 'KG' : 'UND';
    }
};
