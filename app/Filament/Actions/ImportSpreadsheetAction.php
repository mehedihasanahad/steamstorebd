<?php

namespace App\Filament\Actions;

use App\Support\Imports\ImportResult;
use App\Support\Imports\Spreadsheet;
use App\Support\Imports\SpreadsheetImport;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * The "Import from Excel" button above a catalog list.
 *
 * One class for all three imports: the differences between brands, products
 * and cards live in the SpreadsheetImport handed to `importer()`, not here.
 *
 * The import runs in the request rather than on the queue. A catalog upload is
 * a few hundred rows at most, and doing it here is what lets the admin read
 * which rows were refused the moment they press the button instead of hunting
 * for a notification later.
 *
 * How many of those refusals are listed is capped: a notification is not a
 * report, and a wall of 300 lines would hide the count that matters.
 */
class ImportSpreadsheetAction extends Action
{
    /** How many refused rows the notification names before it stops. */
    private const REPORTED_FAILURES = 12;

    /** @var class-string<SpreadsheetImport>|null */
    protected ?string $importer = null;

    public static function getDefaultName(): ?string
    {
        return 'importSpreadsheet';
    }

    /** @param class-string<SpreadsheetImport> $importer */
    public function importer(string $importer): static
    {
        $this->importer = $importer;

        return $this;
    }

    /** @return class-string<SpreadsheetImport> */
    public function getImporter(): string
    {
        return $this->importer ?? throw new RuntimeException(
            static::class . ' needs an importer(): pass a ' . SpreadsheetImport::class . ' class.',
        );
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Import from Excel')
            ->icon('heroicon-o-arrow-up-tray')
            ->color('gray')
            ->modalHeading(fn (): string => 'Import ' . $this->getImporter()::label())
            ->modalDescription(fn (): string => 'Upload a .xlsx or .csv file whose first row is the column names. '
                . 'Images are not imported: everything created here is switched off until you add artwork and activate it.')
            ->modalSubmitActionLabel('Import')
            ->modalWidth('xl')
            ->form(fn (): array => [
                FileUpload::make('file')
                    ->label('Spreadsheet')
                    ->required()
                    ->disk('local')
                    ->directory('imports')
                    ->visibility('private')
                    ->acceptedFileTypes([
                        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                        'application/vnd.oasis.opendocument.spreadsheet',
                        'application/vnd.ms-excel',
                        'text/csv',
                        'text/plain',
                    ])
                    ->helperText('Columns: ' . implode(', ', $this->getImporter()::headers())),
            ])
            ->extraModalFooterActions(fn (): array => [$this->makeTemplateAction()])
            ->action(fn (array $data) => $this->runImport($data['file']));
    }

    /** The empty workbook with the right headers, so nobody has to type them. */
    protected function makeTemplateAction(): Action
    {
        return Action::make('downloadTemplate')
            ->label('Download the sample file')
            ->icon('heroicon-o-arrow-down-tray')
            ->link()
            ->action(function (): StreamedResponse {
                $importer = $this->getImporter();

                // The sample is built in the system temp directory and read
                // straight back out. A host that cannot give us one is a host
                // that cannot take an upload either, so say so plainly rather
                // than handing openspout a `false` to open.
                $file = tempnam(sys_get_temp_dir(), 'import-template');

                if ($file === false) {
                    throw new RuntimeException('No writable temporary directory to build the sample file in.');
                }

                $path = Spreadsheet::write($file, $importer::headers(), [$importer::example()]);

                return response()->streamDownload(
                    function () use ($path): void {
                        readfile($path);
                        @unlink($path);
                    },
                    Str::slug($importer::label()) . '-import-template.xlsx',
                    ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
                );
            });
    }

    protected function runImport(string $path): void
    {
        $disk = Storage::disk('local');

        try {
            $importer = $this->getImporter();
            $result   = (new $importer())->import($disk->path($path));
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->danger()
                ->title('That file could not be read')
                ->body($exception->getMessage())
                ->persistent()
                ->send();

            return;
        } finally {
            // The upload is working material, not a record. Keeping it would
            // leave customer-facing pricing sitting in storage for no reason.
            $disk->delete($path);
        }

        $this->notify($result);
    }

    protected function notify(ImportResult $result): void
    {
        $label = $this->getImporter()::label();

        if ($result->isEmpty()) {
            Notification::make()
                ->warning()
                ->title('Nothing to import')
                ->body('That sheet has a header row and no data under it.')
                ->send();

            return;
        }

        $notification = Notification::make()
            ->title($result->created . ' ' . $label . ' imported'
                . ($result->skippedCount() ? ', ' . $result->skippedCount() . ' rows left out' : ''));

        if ($result->skipped === []) {
            $notification->success()->body('They are all switched off until you add images and activate them.')->send();

            return;
        }

        $lines = array_map(e(...), $result->skippedLines(self::REPORTED_FAILURES));

        if ($result->skippedCount() > self::REPORTED_FAILURES) {
            $lines[] = '… and ' . ($result->skippedCount() - self::REPORTED_FAILURES) . ' more.';
        }

        $lines[] = 'Fix those rows and import them again — the rest are already in.';

        $notification
            ->status($result->created > 0 ? 'warning' : 'danger')
            ->body(new HtmlString(implode('<br>', $lines)))
            ->persistent()
            ->send();
    }
}
