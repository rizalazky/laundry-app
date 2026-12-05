<?php

namespace Tests\\Feature;

use App\\Filament\\App\\Resources\\Orders\\Pages\\ListOrders;
use Illuminate\\Foundation\\Testing\\RefreshDatabase;
use Tests\\TestCase;

class OrderListTabsTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_list_no_longer_exposes_filament_tabs(): void
    {
        $this->assertSame([], (new ListOrders())->getTabs());
    }
}
