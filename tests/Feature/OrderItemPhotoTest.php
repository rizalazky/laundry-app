<?php

namespace Tests\Feature;

use App\Actions\Orders\CreateOrder;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemPhoto;
use App\Models\Service;
use App\Models\Tenant;
use App\Models\User;
use App\Services\OrderItemPhotoService;
use DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\TestCase;

#[RequiresPhpExtension('gd')]
class OrderItemPhotoTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Branch $branch;

    private Customer $customer;

    private Service $service;

    private User $owner;

    private Order $order;

    private OrderItem $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenant = Tenant::factory()->create();
        $this->branch = Branch::factory()->for($this->tenant)->create();
        $this->customer = Customer::factory()->for($this->tenant)->create();
        $this->service = Service::factory()->for($this->tenant)->create();
        $this->owner = User::factory()->for($this->tenant)->withRole('tenant_owner')->create();

        $this->order = app(CreateOrder::class)->handle(
            branch: $this->branch,
            user: $this->owner,
            customerId: $this->customer->getKey(),
            items: [['service_id' => $this->service->getKey(), 'quantity' => 1]],
        );

        $this->item = $this->order->items()->sole();
        $this->actingAs($this->owner);
    }

    public function test_intake_photo_is_normalized_to_webp_and_stored_privately_with_a_thumbnail(): void
    {
        Storage::fake('local');
        app(OrderItemPhotoService::class)->storeForItem($this->item, $this->owner, [
            UploadedFile::fake()->image('front.png', 80, 60),
        ]);

        $photo = $this->item->photos()->sole();

        $this->assertSame('image/png', $photo->mime_type);
        $this->assertSame(80, $photo->width);
        $this->assertSame(60, $photo->height);
        $this->assertSame('webp', pathinfo($photo->path, PATHINFO_EXTENSION));
        $this->assertSame('webp', pathinfo($photo->thumbnail_path, PATHINFO_EXTENSION));
        Storage::disk('local')->assertExists($photo->path);
        Storage::disk('local')->assertExists($photo->thumbnail_path);

        $this->assertDatabaseHas('activity_logs', [
            'tenant_id' => $this->tenant->getKey(),
            'action' => 'order_item.photo_uploaded',
            'subject_type' => OrderItemPhoto::class,
            'subject_id' => $photo->getKey(),
        ]);
    }

    public function test_each_order_item_is_limited_to_five_photos(): void
    {
        Storage::fake('local');
        $uploads = array_map(
            fn (int $index): UploadedFile => UploadedFile::fake()->image("photo-{$index}.png", 30, 30),
            range(1, 5),
        );

        app(OrderItemPhotoService::class)->storeForItem($this->item, $this->owner, $uploads);

        $this->assertSame(5, $this->item->photos()->count());

        try {
            app(OrderItemPhotoService::class)->storeForItem($this->item, $this->owner, [
                UploadedFile::fake()->image('sixth.png', 30, 30),
            ]);
            $this->fail('A sixth photo must be rejected.');
        } catch (DomainException $exception) {
            $this->assertSame('Maksimal 5 foto untuk setiap item.', $exception->getMessage());
        }

        $this->assertSame(5, $this->item->photos()->count());
    }


    public function test_uploads_over_five_megabytes_are_rejected(): void
    {
        $this->expectException(DomainException::class);

        app(OrderItemPhotoService::class)->storeForItem($this->item, $this->owner, [
            UploadedFile::fake()->create('oversized.jpg', 5121, 'image/jpeg'),
        ]);
    }

    public function test_file_extension_must_match_the_actual_image_content(): void
    {
        $this->expectException(DomainException::class);

        app(OrderItemPhotoService::class)->storeForItem($this->item, $this->owner, [
            UploadedFile::fake()->createWithContent('spoofed.jpg', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+/p4QAAAAASUVORK5CYII=')),
        ]);
    }

    public function test_private_photo_route_requires_order_access_and_streams_webp(): void
    {
        Storage::fake('local');
        app(OrderItemPhotoService::class)->storeForItem($this->item, $this->owner, [
            UploadedFile::fake()->image('front.png', 30, 30),
        ]);

        $photo = $this->item->photos()->sole();

        $this->get(route('orders.item-photos.show', $photo))
            ->assertOk()
            ->assertHeader('content-type', 'image/webp');

        Auth::logout();
        $otherTenant = Tenant::factory()->create();
        $otherOwner = User::factory()->for($otherTenant)->withRole('tenant_owner')->create();

        $this->actingAs($otherOwner)
            ->get(route('orders.item-photos.show', $photo))
            ->assertNotFound();
    }

    public function test_photo_deletion_is_manager_only_and_keeps_an_audit_record(): void
    {
        Storage::fake('local');
        app(OrderItemPhotoService::class)->storeForItem($this->item, $this->owner, [
            UploadedFile::fake()->image('front.png', 30, 30),
        ]);

        $photo = $this->item->photos()->sole();
        $imagePath = $photo->path;
        $thumbnailPath = $photo->thumbnail_path;

        $cashier = User::factory()->for($this->tenant)->withRole('cashier')->create();
        $cashier->branches()->attach($this->branch);

        $this->actingAs($cashier);

        try {
            app(OrderItemPhotoService::class)->delete($photo, $cashier);
            $this->fail('Cashiers must not delete intake photos.');
        } catch (DomainException) {
            $this->assertDatabaseHas('order_item_photos', [
                'id' => $photo->getKey(),
                'deleted_at' => null,
            ]);
        }

        $this->actingAs($this->owner);
        app(OrderItemPhotoService::class)->delete($photo, $this->owner);

        $this->assertSoftDeleted('order_item_photos', ['id' => $photo->getKey()]);
        Storage::disk('local')->assertMissing($imagePath);
        Storage::disk('local')->assertMissing($thumbnailPath);
        $this->assertDatabaseHas('order_item_photos', [
            'id' => $photo->getKey(),
            'deleted_by' => $this->owner->getKey(),
        ]);
        $this->assertDatabaseHas('activity_logs', [
            'tenant_id' => $this->tenant->getKey(),
            'action' => 'order_item.photo_deleted',
            'subject_type' => OrderItemPhoto::class,
            'subject_id' => $photo->getKey(),
        ]);
    }


    public function test_intake_photos_are_retained_after_order_completion(): void
    {
        Storage::fake('local');

        app(OrderItemPhotoService::class)->storeForItem($this->item, $this->owner, [
            UploadedFile::fake()->image('garment.png', 30, 30),
        ]);

        $photo = $this->item->photos()->sole();
        $this->order->forceFill(['status' => 'completed'])->save();

        Storage::disk('local')->assertExists($photo->path);
        Storage::disk('local')->assertExists($photo->thumbnail_path);
        $this->assertSame(1, $this->item->photos()->count());
    }

    public function test_intake_photos_cannot_be_added_after_the_order_has_started_processing(): void
    {
        $this->order->forceFill(['status' => 'washing'])->save();

        $this->expectException(DomainException::class);

        app(OrderItemPhotoService::class)->storeForItem($this->item, $this->owner, [
            UploadedFile::fake()->image('late.png', 30, 30),
        ]);
    }
}
