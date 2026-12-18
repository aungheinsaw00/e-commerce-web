<?php

namespace Tests\Feature;

use App\Models\Inventory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminInventoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_inventory_adjustment_records_movement_and_respects_reservations(): void
    {
        $inventory = Inventory::factory()->create(['stock_quantity' => 10, 'reserved_quantity' => 4]);
        $this->actingAs(User::factory()->admin()->create())->get(route('admin.inventory.index'))->assertOk();
        $this->patch(route('admin.inventory.update', $inventory), ['adjustment' => 5, 'note' => 'Delivery received'])->assertRedirect();
        $this->assertSame(15, $inventory->fresh()->stock_quantity);
        $this->assertDatabaseHas('inventory_movements', ['variant_id' => $inventory->variant_id, 'type' => 'IN', 'quantity' => 5]);
        $this->patch(route('admin.inventory.update', $inventory), ['adjustment' => -12, 'note' => 'Correction'])->assertSessionHasErrors('adjustment');
        $this->assertSame(15, $inventory->fresh()->stock_quantity);
    }

    public function test_members_cannot_change_inventory(): void
    {
        $inventory = Inventory::factory()->create();
        $this->actingAs(User::factory()->activeMember()->create())->patch(route('admin.inventory.update', $inventory), ['adjustment' => 5, 'note' => 'Attempt'])->assertForbidden();
    }
}
