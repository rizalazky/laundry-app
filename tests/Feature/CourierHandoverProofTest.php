<?php

namespace Tests\Feature;

use App\Actions\CourierTasks\UpdateCourierTaskStatus;
use App\Actions\Orders\CompleteOrderHandover;
use App\Enums\CourierTaskStatus;
use App\Enums\CourierTaskType;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Branch;
use App\Models\CourierTask;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemProgress;
use App\Models\Permission;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\User;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CourierHandoverProofTest extends TestCase
{
    use RefreshDatabase;

    public function test_delivery_completion_without_recipient_name_is_rejected(): void
    {
        [, , $order, , $courier, $task] = $this->deliveryInProgress();

        try {
            app(UpdateCourierTaskStatus::class)->handle($task, CourierTaskStatus::Completed, $courier);
            $this->fail('Delivery completion without a recipient name should be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame('Nama penerima wajib diisi saat menyelesaikan tugas delivery.', $exception->getMessage());
        }

        $this->assertSame(CourierTaskStatus::InProgress, $task->fresh()->status);
        $this->assertSame(OrderStatus::Ready, $order->fresh()->status);
    }

    public function test_delivery_completion_stores_recipient_and_proof_photo_and_order_stays_ready(): void
    {
        Storage::fake('local');
        [, , $order, , $courier, $task] = $this->deliveryInProgress();

        $photo = UploadedFile::fake()->image('bukti.jpg', 800, 600);
        $completed = app(UpdateCourierTaskStatus::class)->handle(
            $task,
            CourierTaskStatus::Completed,
            $courier,
            '  Ibu Sari (istri pelanggan)  ',
            $photo,
        );

        $this->assertSame('Ibu Sari (istri pelanggan)', $completed->recipient_name);
        $this->assertNotNull($completed->proof_photo_path);
        $this->assertNotNull($completed->proof_thumbnail_path);
        Storage::disk('local')->assertExists($completed->proof_photo_path);
        Storage::disk('local')->assertExists($completed->proof_thumbnail_path);
        $this->assertStringStartsWith("courier-proofs/{$order->tenant_id}/", $completed->proof_photo_path);

        // Order does NOT auto-complete: it stays Ready awaiting cashier confirmation.
        $order->refresh();
        $this->assertSame(OrderStatus::Ready, $order->status);
        $this->assertTrue($order->isDeliveredAwaitingConfirmation());
        $this->assertSame($completed->id, $order->completedDeliveryTask()?->id);
    }

    public function test_cashier_handover_still_closes_delivered_order(): void
    {
        [$tenant, $branch, $order, , $courier, $task] = $this->deliveryInProgress();
        app(UpdateCourierTaskStatus::class)->handle($task, CourierTaskStatus::Completed, $courier, 'Bapak Budi');

        $cashier = User::factory()->for($tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($branch);
        $this->grant($tenant, 'cashier', 'orders.handover');

        $this->actingAs($cashier);
        app(CompleteOrderHandover::class)->handle($order->fresh(), $cashier);

        $order->refresh();
        $this->assertSame(OrderStatus::Completed, $order->status);
        $this->assertFalse($order->isDeliveredAwaitingConfirmation());
    }

    public function test_proof_photo_is_tenant_isolated(): void
    {
        Storage::fake('local');
        [$tenant, $branch, $order, $owner, $courier, $task] = $this->deliveryInProgress();
        $completed = app(UpdateCourierTaskStatus::class)->handle(
            $task,
            CourierTaskStatus::Completed,
            $courier,
            'Ibu Sari',
            UploadedFile::fake()->image('bukti.jpg', 400, 300),
        );
        $this->grant($tenant, 'tenant_owner', 'courier_tasks.view');

        auth()->logout();
        $otherTenant = Tenant::factory()->create();
        $otherOwner = User::factory()->for($otherTenant)->withRole('tenant_owner')->create();
        $this->grant($otherTenant, 'tenant_owner', 'courier_tasks.view');

        $this->actingAs($otherOwner)
            ->get(route('courier-tasks.proof.show', $completed))
            ->assertNotFound();

        $this->actingAs($owner)
            ->get(route('courier-tasks.proof.show', $completed))
            ->assertOk();
    }

    private function grant(Tenant $tenant, string $role, string $slug): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['slug' => $slug],
            ['name' => $slug, 'group' => 'Operasional'],
        );
        RolePermission::query()->firstOrCreate([
            'tenant_id' => $tenant->id,
            'role' => $role,
            'permission_id' => $permission->id,
        ]);
    }

    private function deliveryInProgress(): array
    {
        $tenant = Tenant::factory()->create();
        $branch = Branch::factory()->for($tenant)->create();
        $customer = Customer::factory()->for($tenant)->create(['address' => 'Alamat pelanggan']);
        $order = Order::factory()->create([
            'tenant_id' => $tenant->id,
            'branch_id' => $branch->id,
            'customer_id' => $customer->id,
            'status' => OrderStatus::Ready,
            'payment_status' => PaymentStatus::Paid,
            'total' => '7000.00',
            'paid_amount' => '7000.00',
        ]);
        $item = OrderItem::factory()->create(['order_id' => $order->id]);
        OrderItemProgress::query()->create([
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'order_item_id' => $item->id,
            'status' => OrderStatus::Ready,
        ]);
        $owner = User::factory()->for($tenant)->withRole('tenant_owner')->create();
        $courier = User::factory()->for($tenant)->withRole('courier')->create();
        $courier->branches()->attach($branch);
        $this->grant($tenant, 'courier', 'courier_tasks.update');
        $this->grant($tenant, 'courier', 'courier_tasks.view');

        $task = CourierTask::query()->create([
            'tenant_id' => $tenant->id,
            'order_id' => $order->id,
            'courier_id' => $courier->id,
            'created_by' => $owner->id,
            'task_type' => CourierTaskType::Delivery,
            'address' => 'Alamat pelanggan',
            'status' => CourierTaskStatus::Assigned,
        ]);

        $this->actingAs($courier);
        $task = app(UpdateCourierTaskStatus::class)->handle($task, CourierTaskStatus::InProgress, $courier);

        return [$tenant, $branch, $order, $owner, $courier, $task];
    }
}
