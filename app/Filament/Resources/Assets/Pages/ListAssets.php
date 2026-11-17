<?php

namespace App\Filament\Resources\Assets\Pages;

use App\Filament\Resources\Assets\AssetResource;
use App\Models\Asset;
use Filament\Forms\Components\Select;
use Filament\Resources\Pages\ListRecords;

use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Storage;

class ListAssets extends ListRecords
{
    protected static string $resource = AssetResource::class;

    protected function getHeaderActions(): array
    {
        return [

            CreateAction::make()->label('Alta'),

            Action::make('export')
                ->label('Exportar')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->modalHeading('Exportar activos a CSV')
                ->modalDescription('Dejá los filtros vacíos para exportar todos los activos.')
                ->modalSubmitActionLabel('Exportar')
                ->form([
                    Select::make('status')
                        ->label('Estado')
                        ->multiple()
                        ->options([
                            'available'  => 'Disponible',
                            'assigned'   => 'En uso',
                            'in_transit' => 'En devolución',
                            'retired'    => 'Dado de baja',
                        ])
                        ->placeholder('Todos'),

                    Select::make('device')
                        ->label('Dispositivo')
                        ->multiple()
                        ->options(fn () => Asset::whereNotNull('device')
                            ->where('device', '!=', '')
                            ->distinct()
                            ->orderBy('device')
                            ->pluck('device', 'device')
                            ->all())
                        ->searchable()
                        ->placeholder('Todos'),
                ])
                ->action(function (array $data) {
                    $statusLabels = [
                        'available'  => 'Disponible',
                        'assigned'   => 'En uso',
                        'in_transit' => 'En devolución',
                        'retired'    => 'Dado de baja',
                    ];

                    $query = Asset::query()
                        ->with(['assignments.person'])
                        ->orderBy('device')
                        ->orderBy('brand');

                    if (! empty($data['status'])) {
                        $query->whereIn('status', $data['status']);
                    }

                    if (! empty($data['device'])) {
                        $query->whereIn('device', $data['device']);
                    }

                    $assets = $query->get();

                    if ($assets->isEmpty()) {
                        Notification::make()
                            ->title('Sin resultados')
                            ->body('Ningún activo coincide con los filtros elegidos.')
                            ->warning()
                            ->send();
                        return null;
                    }

                    $filename = 'activos-' . now()->format('Y-m-d_His') . '.csv';

                    return response()->streamDownload(function () use ($assets, $statusLabels) {
                        $handle = fopen('php://output', 'w');

                        // BOM para que Excel abra bien los acentos
                        fwrite($handle, "\xEF\xBB\xBF");

                        fputcsv($handle, [
                            'Dispositivo', 'Marca', 'Modelo', 'CPU', 'RAM', 'Disco',
                            'Nº Serie', 'Estado', 'Persona asignada',
                        ], ';');

                        foreach ($assets as $asset) {
                            // assignments excluye las eliminadas (SoftDeletes)
                            $person = $asset->assignments->first()?->person?->name;

                            fputcsv($handle, [
                                $asset->device,
                                $asset->brand,
                                $asset->model,
                                $asset->cpu,
                                $asset->ram,
                                $asset->disk,
                                $asset->serial,
                                $statusLabels[$asset->status] ?? $asset->status,
                                $person,
                            ], ';');
                        }

                        fclose($handle);
                    }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
                }),

            Action::make('import')
                ->label('Importar')
                ->icon('heroicon-o-arrow-up-tray')

                ->form([
                    FileUpload::make('file')
                        ->required()
                        ->acceptedFileTypes(['text/csv']),
                ])

                ->action(function ($data) {

                    if (! isset($data['file']) || ! Storage::exists($data['file'])) {
                        return;
                    }

                    $path = Storage::path($data['file']);
                    $file = fopen($path, 'r');

                    if (! $file) {
                        return;
                    }

                    // Detectar delimitador real
                    $firstLine = fgets($file);

                    if (substr_count($firstLine, "\t") > 1) {
                        $delimiter = "\t";
                    } elseif (substr_count($firstLine, ';') > 1) {
                        $delimiter = ';';
                    } else {
                        $delimiter = ',';
                    }

                    rewind($file);

                    // Leer encabezado
                    $header = fgetcsv($file, 0, $delimiter);

                    // Fix BOM (Excel/Sheets agrega caracteres invisibles)
                    if ($header && isset($header[0])) {
                        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
                    }

                    $header = array_map(
                        fn ($h) => strtolower(trim($h)),
                        $header
                    );

                    // Control de duplicados
                    $serialsInFile = [];
                    $duplicatesInFile = [];
                    $duplicatesInDatabase = [];

                    while (($row = fgetcsv($file, 0, $delimiter)) !== false) {

                        if (empty(array_filter($row))) {
                            continue;
                        }

                        // Asegurar tamaño correcto
                        $row = array_pad($row, count($header), null);

                        $dataRow = array_combine($header, $row);

                        // Limpieza general
                        $clean = fn ($v) => preg_replace('/\s+/u', ' ', trim($v ?? ''));

                        $device = $clean($dataRow['device'] ?? '');
                        $brand  = ucfirst(strtolower($clean($dataRow['brand'] ?? '')));
                        $model  = $clean($dataRow['model'] ?? '');
                        $cpu    = $clean($dataRow['cpu'] ?? '');
                        $ram    = strtoupper($clean($dataRow['ram'] ?? ''));
                        $disk   = strtoupper($clean($dataRow['disk'] ?? ''));

                        // Limpiar serial
                        $serial = $clean($dataRow['serial'] ?? '');
                        $serial = preg_replace('/^serie:\s*/i', '', $serial);
                        $serial = $serial ?: null;

                        /*
                         |--------------------------------------------------------------------------
                         | Validar duplicados dentro del mismo archivo
                         |--------------------------------------------------------------------------
                         */
                        if ($serial) {
                            if (in_array($serial, $serialsInFile, true)) {
                                $duplicatesInFile[] = $serial;
                                continue; // No importar esta fila
                            }

                            $serialsInFile[] = $serial;
                        }

                        /*
                         |--------------------------------------------------------------------------
                         | Si existe serial:
                         | - Actualiza el activo
                         | - Recalcula el estado
                         |--------------------------------------------------------------------------
                         */
                        if ($serial) {

                            $alreadyExists = Asset::where('serial', $serial)->exists();

                            if ($alreadyExists) {
                                $duplicatesInDatabase[] = $serial;
                            }

                            $asset = Asset::updateOrCreate(
                                ['serial' => $serial],
                                [
                                    'device' => $device,
                                    'brand'  => $brand,
                                    'model'  => $model,
                                    'cpu'    => $cpu ?: null,
                                    'ram'    => $ram ?: null,
                                    'disk'   => $disk ?: null,
                                ]
                            );

                            // Si no está retirado, recalcular estado real
                            if ($asset->status !== 'retired') {
                                $asset->status = $asset->assignments()->exists()
                                    ? 'assigned'
                                    : 'available';

                                $asset->save();
                            }

                        } else {
                            /*
                             |--------------------------------------------------------------------------
                             | Sin serial: siempre crear nuevo
                             |--------------------------------------------------------------------------
                             */
                            Asset::create([
                                'device' => $device,
                                'brand'  => $brand,
                                'model'  => $model,
                                'cpu'    => $cpu ?: null,
                                'ram'    => $ram ?: null,
                                'disk'   => $disk ?: null,
                                'serial' => null,
                                'status' => 'available',
                            ]);
                        }
                    }

                    fclose($file);

                    /*
                     |--------------------------------------------------------------------------
                     | Mostrar resultado de la importación
                     |--------------------------------------------------------------------------
                     */
                    $duplicatesInFile = array_unique($duplicatesInFile);
                    $duplicatesInDatabase = array_unique($duplicatesInDatabase);

                    if (! empty($duplicatesInFile) || ! empty($duplicatesInDatabase)) {

                        $message = '';

                        if (! empty($duplicatesInFile)) {
                            $message .= 'Duplicados dentro del archivo (no importados): '
                                . implode(', ', $duplicatesInFile) . '. ';
                        }

                        if (! empty($duplicatesInDatabase)) {
                            $message .= 'Seriales existentes en la base (actualizados, no duplicados): '
                                . implode(', ', $duplicatesInDatabase) . '.';
                        }

                        Notification::make()
                            ->title('Importación finalizada con observaciones')
                            ->warning()
                            ->body($message)
                            ->send();
                    } else {
                        Notification::make()
                            ->title('Importación completada')
                            ->success()
                            ->body('No se detectaron números de serie duplicados.')
                            ->send();
                    }
                }),

        ];
    }
}