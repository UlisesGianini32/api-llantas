<?php

namespace App\Console\Commands;

use App\Models\MeliAccount;
use App\Models\User;
use App\Services\MeliOrderSyncService;
use App\Services\MercadoLibre\MeliOrderSyncHealthStore;
use Illuminate\Console\Command;

class MeliSyncOrderByIdCommand extends Command
{
    protected $signature = 'meli:sync-order
                            {order_id : ID de la orden en Mercado Libre}
                            {--account_id= : ID de la cuenta Mercado Libre propietaria}
                            {--user_id= : ID del usuario (compatibilidad)}
                            {--email= : Email del usuario (compatibilidad)}';

    protected $description = 'Sincroniza una orden puntual de Mercado Libre por order_id usando la cuenta propietaria';

    public function handle(
        MeliOrderSyncService $service,
        MeliOrderSyncHealthStore $healthStore
    ): int {
        $accountIdRaw = $this->option('account_id');
        $userId = $this->option('user_id');
        $email = $this->option('email');
        $orderId = trim((string) $this->argument('order_id'));

        $hasAccountId = $accountIdRaw !== null && trim((string) $accountIdRaw) !== '';
        $hasUserId = $userId !== null && trim((string) $userId) !== '';
        $hasEmail = $email !== null && trim((string) $email) !== '';

        if ($hasAccountId && ($hasUserId || $hasEmail)) {
            $this->error('--account_id no se combina con --user_id o --email.');

            return self::FAILURE;
        }

        if ($hasUserId && $hasEmail) {
            $this->error('--user_id no se combina con --email.');

            return self::FAILURE;
        }

        if (! $hasAccountId && ! $hasUserId && ! $hasEmail) {
            $this->error('Debes indicar --account_id=, --user_id= o --email=.');

            return self::FAILURE;
        }

        $apiUser = null;

        if ($hasAccountId) {
            $accountId = (int) $accountIdRaw;
            if ($accountId <= 0) {
                $this->error('--account_id debe ser un entero positivo.');

                return self::FAILURE;
            }

            $account = MeliAccount::query()
                ->with('user')
                ->whereKey($accountId)
                ->first();

            if (! $account || ! $account->user) {
                $this->error("No se encontró la cuenta Mercado Libre #{$accountId} o su usuario propietario.");

                return self::FAILURE;
            }

            if (empty($account->access_token) && empty($account->refresh_token)) {
                $this->error("La cuenta Mercado Libre #{$accountId} no tiene credenciales vigentes.");

                return self::FAILURE;
            }

            $apiUser = $service->makeApiUserForAccount($account);
        } else {
            $user = $hasUserId
                ? User::find((int) $userId)
                : User::where('email', (string) $email)->first();

            if (! $user) {
                $this->error('No se encontró el usuario. Usa --account_id=, --user_id= o --email=.');

                return self::FAILURE;
            }

            $account = MeliAccount::query()
                ->with('user')
                ->where('user_id', $user->id)
                ->when(filled($user->meli_id), fn ($q) => $q->where('meli_user_id', (string) $user->meli_id))
                ->orderByDesc('is_default')
                ->orderBy('id')
                ->first();

            if ($account) {
                if (empty($account->access_token) && empty($account->refresh_token)) {
                    $this->error("La cuenta Mercado Libre #{$account->id} no tiene credenciales vigentes.");

                    return self::FAILURE;
                }
                $apiUser = $service->makeApiUserForAccount($account);
            } else {
                if (empty($user->access_token) && empty($user->refresh_token)) {
                    $this->error('El usuario no tiene access_token.');

                    return self::FAILURE;
                }
                $apiUser = $user;
            }
        }

        if (! $apiUser) {
            $this->error('No se pudo construir el contexto de credenciales para la cuenta seleccionada.');

            return self::FAILURE;
        }

        try {
            $result = $service->syncOrderById($apiUser, $orderId);

            $this->info('Sincronización puntual completada.');
            $this->line('Cuenta ML: '.($result['meli_account_id'] ?? 'N/A'));
            $this->line('Order ID: '.$result['order_id']);
            $this->line('Seller ID: '.($result['seller_id'] ?? 'N/A'));
            $this->line('Items guardados: '.$result['items']);

            return self::SUCCESS;
        } catch (\Throwable $e) {
            $this->error('Error al sincronizar orden puntual: '.$healthStore->sanitize($e->getMessage()));

            return self::FAILURE;
        }
    }
}
