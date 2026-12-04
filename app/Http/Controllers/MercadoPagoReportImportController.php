<?php

namespace App\Http\Controllers;

use App\Models\MeliAccount;
use App\Models\MpReportImport;
use App\Policies\ReturnCasePolicy;
use App\Services\Profitability\MercadoPagoReportImporterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;

class MercadoPagoReportImportController extends Controller
{
    public function __construct(
        private readonly MercadoPagoReportImporterService $importer,
        private readonly ReturnCasePolicy $policy,
    ) {}

    /**
     * Carga un CSV oficial de Mercado Pago México en almacenamiento privado
     * y genera una previsualización SIN crear eventos financieros ni modificar conciliaciones.
     */
    public function preview(Request $request): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $user->isAdmin(), 403);
        abort_unless((bool) config('profitability.mp_import_enabled', false), 423, 'La importación de reportes de Mercado Pago está deshabilitada en modo de consulta y auditoría (PROFITABILITY_MP_IMPORT_ENABLED=false).');

        $validated = $request->validate([
            'meli_account_id' => ['required', 'integer', 'exists:meli_accounts,id'],
            'report_file' => ['required', 'file', 'mimes:csv,txt', 'max:10240'],
        ]);

        $accountId = (int) $validated['meli_account_id'];
        abort_unless($this->policy->createForAccount($user, $accountId), 403);

        $account = MeliAccount::query()->findOrFail($accountId);
        $file = $request->file('report_file');
        $originalName = (string) $file->getClientOriginalName();

        // Rechazar extensiones engañosas o path traversal
        $ext = strtolower((string) $file->getClientOriginalExtension());
        if (! in_array($ext, ['csv', 'txt'], true) || str_contains($originalName, '..')) {
            return back()->withErrors(['report_file' => 'Extensión o nombre de archivo no permitido. Solo se aceptan archivos CSV oficiales.']);
        }

        // Almacenamiento estrictamente privado
        $storedPath = Storage::disk('local')->putFile("private/mp_reports/account_{$account->id}", $file);
        $fullPath = Storage::disk('local')->path($storedPath);

        try {
            $import = $this->importer->createPreviewFromFile(
                filePath: $fullPath,
                originalFilename: $originalName,
                storedPath: $storedPath,
                account: $account,
                actor: $user,
            );
        } catch (InvalidArgumentException|RuntimeException $e) {
            Storage::disk('local')->delete($storedPath);

            return back()->withErrors(['report_file' => $e->getMessage()]);
        }

        return redirect()
            ->route('profitability.index', ['tab' => 'mercado_pago', 'mp_import_id' => $import->id])
            ->with('success', 'Previsualización generada sin escribir movimientos financieros.');
    }

    /**
     * Confirmación explícita de importación: registra eventos inmutables y vínculos anti-doble-conteo.
     */
    public function confirm(Request $request, MpReportImport $mpReportImport): RedirectResponse
    {
        $user = $request->user();
        abort_unless($user && $this->policy->createForAccount($user, (int) $mpReportImport->meli_account_id), 403);
        abort_unless((bool) config('profitability.mp_import_enabled', false), 423, 'La confirmación de importaciones de Mercado Pago está deshabilitada en modo de consulta y auditoría (PROFITABILITY_MP_IMPORT_ENABLED=false).');

        $accountOwnershipConfirmed = $request->boolean('account_ownership_confirmed', false);

        try {
            $confirmed = $this->importer->confirmImport($mpReportImport, $user, $accountOwnershipConfirmed);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return back()->withErrors(['mp_import' => $e->getMessage()]);
        }

        return redirect()
            ->route('profitability.index', ['tab' => 'mercado_pago', 'mp_import_id' => $confirmed->id])
            ->with('success', "Importación confirmada: {$confirmed->events_created} eventos creados, {$confirmed->links_created} vínculos anti-doble-conteo.");
    }
}
