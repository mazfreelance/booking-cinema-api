<?php

namespace Database\Seeders;

use App\Models\FnbItem;
use Illuminate\Database\Seeder;

class FnbSeeder extends Seeder
{
    public function run(): void
    {
        // Combo items
        FnbItem::factory()->combo()->create([
            'name'        => 'Classic Combo',
            'description' => 'Large popcorn + 2 soft drinks',
            'price'       => 3500.00,
        ]);
        FnbItem::factory()->combo()->create([
            'name'        => 'Family Combo',
            'description' => 'XL popcorn + 4 soft drinks + 2 hotdogs',
            'price'       => 6500.00,
        ]);
        FnbItem::factory()->combo()->create([
            'name'        => 'Snack Combo',
            'description' => 'Medium popcorn + nachos + 1 soft drink',
            'price'       => 2800.00,
        ]);

        // Food/Snacks items
        FnbItem::factory()->foodSnacks()->create([
            'name'        => 'Salted Popcorn',
            'description' => 'Large bucket of freshly popped salted popcorn',
            'price'       => 1200.00,
        ]);
        FnbItem::factory()->foodSnacks()->create([
            'name'        => 'Nachos with Cheese',
            'description' => 'Crispy corn chips served with warm cheese sauce',
            'price'       => 1500.00,
        ]);
        FnbItem::factory()->foodSnacks()->create([
            'name'        => 'Hotdog',
            'description' => 'Grilled beef hotdog in a soft bun with condiments',
            'price'       => 1800.00,
        ]);

        // Beverages items
        FnbItem::factory()->beverages()->create([
            'name'        => 'Soft Drink (Large)',
            'description' => 'Choice of Coke, Sprite, or Fanta — large cup',
            'price'       => 800.00,
        ]);
        FnbItem::factory()->beverages()->create([
            'name'        => 'Bottled Water',
            'description' => '500 ml still mineral water',
            'price'       => 400.00,
        ]);
        FnbItem::factory()->beverages()->create([
            'name'        => 'Fresh Juice',
            'description' => 'Freshly blended orange or tropical juice',
            'price'       => 1000.00,
        ]);
    }
}
