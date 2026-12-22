<?php

namespace App\Http\Controllers;

use App\Models\Employee;
use App\Services\ManagerInventoryMovementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ManagerInventoryController extends Controller
{
    public function receive(Request $request, ManagerInventoryMovementService $movements): JsonResponse
    {
        $manager = $this->manager($request);
        $data = $request->validate([
            'inventory_account_id' => ['required', 'integer', 'min:1'],
            'ingredient_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'string', 'regex:/^\d{1,6}(?:\.\d{1,6})?$/D'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $result = $movements->receive(
            $manager,
            (int) $data['inventory_account_id'],
            (int) $data['ingredient_id'],
            $data['quantity'],
            $data['reason'],
        );

        return response()->json($result, 201);
    }

    public function transfer(Request $request, ManagerInventoryMovementService $movements): JsonResponse
    {
        $manager = $this->manager($request);
        $data = $request->validate([
            'source_inventory_account_id' => ['required', 'integer', 'min:1'],
            'target_inventory_account_id' => ['required', 'integer', 'min:1'],
            'ingredient_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'string', 'regex:/^\d{1,6}(?:\.\d{1,6})?$/D'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $result = $movements->transfer(
            $manager,
            (int) $data['source_inventory_account_id'],
            (int) $data['target_inventory_account_id'],
            (int) $data['ingredient_id'],
            $data['quantity'],
            $data['reason'],
        );

        return response()->json($result, 201);
    }

    public function adjustCount(Request $request, ManagerInventoryMovementService $movements): JsonResponse
    {
        $manager = $this->manager($request);
        $data = $request->validate([
            'inventory_account_id' => ['required', 'integer', 'min:1'],
            'ingredient_id' => ['required', 'integer', 'min:1'],
            'counted_quantity' => ['required', 'string', 'regex:/^\d{1,6}(?:\.\d{1,6})?$/D'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $result = $movements->adjustCount(
            $manager,
            (int) $data['inventory_account_id'],
            (int) $data['ingredient_id'],
            $data['counted_quantity'],
            $data['reason'],
        );

        return response()->json($result, ($result['adjusted'] ?? true) ? 201 : 200);
    }

    public function index(Request $request): JsonResponse
    {
        $this->manager($request);
        $filters = $request->validate([
            'search' => ['nullable', 'string', 'max:128'],
            'inventory_account_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $balances = DB::table('inventory_balances')
            ->join('ingredients', 'ingredients.id', '=', 'inventory_balances.ingredient_id')
            ->join('inventory_accounts', 'inventory_accounts.id', '=', 'inventory_balances.inventory_account_id')
            ->leftJoin('locations', 'locations.id', '=', 'inventory_accounts.location_id')
            ->leftJoin('mobile_carts', 'mobile_carts.id', '=', 'inventory_accounts.mobile_cart_id')
            ->when(
                isset($filters['inventory_account_id']),
                fn ($query) => $query->where('inventory_accounts.id', $filters['inventory_account_id']),
            )
            ->when(isset($filters['search']), function ($query) use ($filters): void {
                $search = trim($filters['search']);
                $query->where(function ($nested) use ($search): void {
                    $nested->where('ingredients.name', 'ilike', '%'.$search.'%')
                        ->orWhere('ingredients.code', 'ilike', '%'.$search.'%')
                        ->orWhere('locations.name', 'ilike', '%'.$search.'%')
                        ->orWhere('mobile_carts.asset_code', 'ilike', '%'.$search.'%');
                });
            })
            ->orderBy('inventory_accounts.id')
            ->orderBy('ingredients.name')
            ->get([
                'inventory_accounts.id as inventory_account_id',
                'inventory_accounts.is_active as inventory_account_active',
                'inventory_accounts.location_id',
                'locations.name as location_name',
                'inventory_accounts.mobile_cart_id',
                'mobile_carts.asset_code as mobile_cart_code',
                'mobile_carts.name as mobile_cart_name',
                'mobile_carts.status as mobile_cart_status',
                'ingredients.id as ingredient_id',
                'ingredients.code as ingredient_code',
                'ingredients.name as ingredient_name',
                'ingredients.unit',
                'ingredients.is_active as ingredient_active',
                'inventory_balances.on_hand_quantity',
                'inventory_balances.reserved_quantity',
                DB::raw('(inventory_balances.on_hand_quantity - inventory_balances.reserved_quantity) as available_quantity'),
                'inventory_balances.updated_at',
            ]);

        $transactions = DB::table('inventory_transactions')
            ->join('inventory_accounts', 'inventory_accounts.id', '=', 'inventory_transactions.inventory_account_id')
            ->join('ingredients', 'ingredients.id', '=', 'inventory_transactions.ingredient_id')
            ->leftJoin('locations', 'locations.id', '=', 'inventory_accounts.location_id')
            ->leftJoin('mobile_carts', 'mobile_carts.id', '=', 'inventory_accounts.mobile_cart_id')
            ->when(
                isset($filters['inventory_account_id']),
                fn ($query) => $query->where('inventory_accounts.id', $filters['inventory_account_id']),
            )
            ->orderByDesc('inventory_transactions.occurred_at')
            ->orderByDesc('inventory_transactions.id')
            ->limit(100)
            ->get([
                'inventory_transactions.id',
                'inventory_transactions.inventory_account_id',
                'inventory_transactions.movement_reference',
                'locations.name as location_name',
                'mobile_carts.asset_code as mobile_cart_code',
                'mobile_carts.name as mobile_cart_name',
                'mobile_carts.status as mobile_cart_status',
                'ingredients.name as ingredient_name',
                'ingredients.unit',
                'inventory_transactions.transaction_type',
                'inventory_transactions.quantity_change',
                'inventory_transactions.on_hand_before',
                'inventory_transactions.on_hand_after',
                'inventory_transactions.reserved_before',
                'inventory_transactions.reserved_after',
                'inventory_transactions.actor_type',
                'inventory_transactions.actor_id',
                'inventory_transactions.occurred_at',
                'inventory_transactions.reason',
            ]);

        $accounts = DB::table('inventory_accounts')
            ->leftJoin('locations', 'locations.id', '=', 'inventory_accounts.location_id')
            ->leftJoin('mobile_carts', 'mobile_carts.id', '=', 'inventory_accounts.mobile_cart_id')
            ->orderBy('inventory_accounts.id')
            ->get([
                'inventory_accounts.id',
                'inventory_accounts.location_id',
                'locations.name as location_name',
                'locations.location_type',
                'locations.status as location_status',
                'inventory_accounts.mobile_cart_id',
                'mobile_carts.asset_code as mobile_cart_code',
                'mobile_carts.name as mobile_cart_name',
                'mobile_carts.status as mobile_cart_status',
                'inventory_accounts.is_active',
            ]);

        $ingredients = DB::table('ingredients')
            ->where('is_active', true)
            ->orderBy('name')
            ->get(['id', 'code', 'name', 'unit']);

        return response()->json([
            'accounts' => $accounts,
            'balances' => $balances,
            'transactions' => $transactions,
            'ingredients' => $ingredients,
        ]);
    }

    private function manager(Request $request): Employee
    {
        $employee = $request->user()?->employee;
        abort_unless(
            $employee !== null
                && $employee->terminated_at === null
                && $employee->hasRole('manager'),
            403,
            'An active Manager account is required.',
        );

        return $employee;
    }
}
