<?php

namespace App\Filament\Support;

use App\Actions\Admin\RecordAdminAuditAction;
use Filament\Actions\Action;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Botón "Descargar" de las consultas: baja lo que la tabla muestra, con sus filtros y búsqueda.
 */
class CsvDownload
{
    /**
     * @param  array<string, callable(Model): mixed>  $columns  título => valor
     */
    public static function action(string $filename, array $columns): Action
    {
        return Action::make('download')
            ->label('Descargar')
            ->icon(Heroicon::OutlinedArrowDownTray)
            ->action(function ($livewire) use ($filename, $columns): StreamedResponse {
                $query = $livewire->getFilteredSortedTableQuery();

                // Son datos personales: queda registro de quién los bajó.
                app(RecordAdminAuditAction::class)->execute(
                    event: 'report.downloaded',
                    action: 'download',
                    context: ['report' => $filename, 'rows' => (clone $query)->count()],
                );

                return response()->streamDownload(function () use ($query, $columns): void {
                    $file = fopen('php://output', 'w');
                    // Marca UTF-8 y punto y coma: Excel en español abre las tildes y las columnas bien.
                    fwrite($file, "\xEF\xBB\xBF");
                    fputcsv($file, array_keys($columns), ';', '"', '');

                    foreach ($query->lazy(500) as $record) {
                        fputcsv($file, array_map(fn (callable $value): string => self::cell($value($record)), $columns), ';', '"', '');
                    }

                    fclose($file);
                }, $filename.'-'.now()->format('Y-m-d').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
            });
    }

    /**
     * El nombre lo escribe el cliente: que Excel no lo tome como una fórmula.
     */
    public static function cell(mixed $value): string
    {
        $value = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }
}
