<?php

namespace Database\Seeders;

use App\Enums\OrderStatus;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Item;
use App\Models\SubCategory;
use App\Models\Supplier;
use App\Models\User;
use App\Services\GrnService;
use App\Services\OrderService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Realistic demo data for presentations and end-to-end tests.
 * Accounts:  admin@beautyflow.test / Admin12345   customer@beautyflow.test / Customer123
 */
class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::firstOrCreate(['email' => 'admin@beautyflow.test'], ['name' => 'Demo Admin', 'password' => Hash::make('Admin12345'), 'user_type' => 'A']);
        $admin->forceFill(['email_verified_at' => now()])->save();

        $customerUser = User::firstOrCreate(['email' => 'customer@beautyflow.test'], ['name' => 'Demo Customer', 'password' => Hash::make('Customer123'), 'user_type' => 'C']);
        Customer::firstOrCreate(['user_id' => $customerUser->id], [
            'cus_code' => 'CUS'.str_pad((string) (Customer::withTrashed()->count() + 1), 5, '0', STR_PAD_LEFT),
            'fname' => 'Demo', 'lname' => 'Customer', 'email' => 'customer@beautyflow.test', 'phone' => '0770000001',
            'address' => '25 Flower Road', 'city' => 'Colombo', 'postal_code' => '00700',
        ]);

        $supplier = Supplier::firstOrCreate(['email' => 'sales@ceylonbeauty.test'], [
            'sup_code' => 'SUP'.str_pad((string) (Supplier::withTrashed()->count() + 1), 5, '0', STR_PAD_LEFT),
            'fname' => 'Ceylon Beauty', 'lname' => 'Imports', 'phone' => '0112000001', 'city' => 'Colombo',
            'lead_time_days' => 5, 'payment_terms' => 'Net 30', 'created_by' => $admin->id, 'currentBalance' => 0,
        ]);

        $catalogue = [
            'Skin Care' => ['Serums' => [['Vitamin C Brightening Serum', 1800, 3200], ['Niacinamide 10% Serum', 1500, 2900]], 'Moisturisers' => [['Aloe Hydrating Gel', 900, 1650]]],
            'Makeup' => ['Lips' => [['Velvet Matte Lipstick', 700, 1350], ['Tinted Lip Balm', 400, 850]], 'Face' => [['Silk Finish Foundation', 2200, 3900]]],
            'Hair Care' => ['Oils' => [['Argan Repair Hair Oil', 1300, 2450]]],
        ];

        $grnLines = [];
        foreach ($catalogue as $catName => $subs) {
            $cat = Category::firstOrCreate(['name' => $catName], ['description' => "$catName essentials", 'created_by' => $admin->id]);
            foreach ($subs as $subName => $products) {
                $sub = SubCategory::firstOrCreate(['name' => $subName, 'category_id' => $cat->id], ['created_by' => $admin->id]);
                $brand = Brand::firstOrCreate(['name' => 'Lumière '.$subName], ['category_id' => $cat->id, 'sub_category_id' => $sub->id, 'created_by' => $admin->id]);
                foreach ($products as [$name, $cost, $price]) {
                    $item = Item::firstOrCreate(['item_name' => $name], [
                        'item_code' => 'ITEM'.str_pad((string) (Item::withTrashed()->max('id') + 1), 5, '0', STR_PAD_LEFT),
                        'category_id' => $cat->id, 'sub_category_id' => $sub->id, 'brand_id' => $brand->id, 'supplier_id' => $supplier->id,
                        'cost_price' => $cost, 'avg_price' => $cost, 'list_price' => $price, 'reorder_level' => 8, 'status' => true,
                        'description' => "$name by Lumière. Dermatologically tested.", 'unit_of_measure' => 'pcs', 'created_by' => $admin->id,
                    ]);
                    if ((int) $item->fresh()->stock_qty === 0) {
                        $grnLines[] = ['item_id' => $item->id, 'batch_number' => 'DEMO-'.$item->id, 'expiry_date' => now()->addMonths(14)->toDateString(), 'qty_received' => 40, 'qty_rejected' => 0, 'unit_cost' => $cost];
                    }
                }
            }
        }

        if ($grnLines) {
            app(GrnService::class)->create(['supplier_id' => $supplier->id, 'expected_date' => now()->subDays(3)->toDateString(), 'received_date' => now()->subDays(2)->toDateString(), 'supplier_invoice_no' => 'DEMO-INV-1', 'items' => $grnLines], $admin->id);
            // A short-dated batch to demonstrate the near-expiry alert.
            $first = $grnLines[0];
            app(GrnService::class)->create(['supplier_id' => $supplier->id, 'received_date' => now()->toDateString(), 'items' => [array_merge($first, ['batch_number' => 'DEMO-SHORT', 'expiry_date' => now()->addDays(20)->toDateString(), 'qty_received' => 6])]], $admin->id);

            // One delivered order so reports and reviews have data.
            $orders = app(OrderService::class);
            $order = $orders->place($customerUser->load('customer'), [['item_id' => $grnLines[1]['item_id'], 'quantity' => 2]], ['name' => 'Demo Customer', 'phone' => '0770000001', 'address' => '25 Flower Road', 'city' => 'Colombo']);
            foreach ([OrderStatus::Confirmed, OrderStatus::Processing, OrderStatus::Shipped, OrderStatus::Delivered] as $status) {
                $order = $orders->transition($order, $status, $admin);
            }
        }

        $this->command?->info('Demo data ready. Admin: admin@beautyflow.test / Admin12345 — Customer: customer@beautyflow.test / Customer123');
    }
}
