<?php

namespace Tests\Feature;

use App\Models\{ExportCustomer, User};
use App\Services\ExportCustomerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExportCustomerWarehouseAddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_address_required_fields_follow_selected_country_and_keep_postal_code_as_text(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $url = route('export.customers.store');
        $data = ['code' => 'WAREHOUSE-US', 'name' => 'US Customer'];
        $this->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('warehouse_address');
        $this->postJson($url, $data + ['warehouse_address' => ['country' => 'ZZ', 'line_1' => '123 Example Road']])
            ->assertUnprocessable()->assertJsonValidationErrors('warehouse_address.country');

        $address = ['country' => 'US', 'line_1' => '123 Example Road', 'region' => 'Massachusetts', 'city' => 'Boston'];
        $this->postJson($url, $data + ['warehouse_address' => $address])->assertUnprocessable()
            ->assertJsonValidationErrors('warehouse_address.postal_code');
        $this->assertDatabaseCount('export_customers', 0);

        $address['postal_code'] = '02108';
        $this->post($url, $data + ['warehouse_address' => $address])->assertRedirect(route('export.customers.index'));
        $customer = ExportCustomer::sole();
        $this->assertTrue($customer->is_active);
        $this->assertEquals($address, $customer->warehouse_address);
        $this->get(route('export.customers.index'))->assertOk()->assertSee('123 Example Road')->assertSee('Amerika Serikat');
        $this->get(route('export.customers.edit', $customer))->assertOk()->assertSee('02108')->assertSee('ZIP code')
            ->assertDontSee('Referensi wilayah')->assertDontSee('Aktif untuk pemetaan dan rencana baru')
            ->assertDontSee('Nonaktif tidak membatalkan')->assertDontSee('name="is_active"', false);
    }

    public function test_legacy_customer_can_be_completed_with_a_manually_entered_address_without_postal_code(): void
    {
        $this->withoutVite();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $data = ['code' => 'WAREHOUSE-HK', 'name' => 'HK Customer', 'is_active' => false];
        $customer = app(ExportCustomerService::class)->save($data, $admin);
        $this->get(route('export.customers.index'))->assertOk()->assertSee('Alamat belum lengkap');

        $url = route('export.customers.update', $customer);
        $data['revision'] = $customer->revision;
        $this->putJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('warehouse_address');
        $this->assertNull($customer->fresh()->warehouse_address);

        $address = ['country' => 'HK', 'line_1' => '示例大廈 5 樓', 'region' => 'Kowloon', 'city' => 'Kwun Tong Industrial Area'];
        $this->put($url, $data + ['warehouse_address' => $address + ['postal_code' => '000000']])
            ->assertRedirect(route('export.customers.index'));
        $this->assertEquals($address, $customer->fresh()->warehouse_address);
        $this->assertTrue($customer->fresh()->is_active);
        $this->get(route('export.customers.index'))->assertOk()->assertDontSee('Alamat belum lengkap');
    }

    public function test_location_suggestions_respect_country_and_indonesian_city_hierarchy(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin);
        $endpoint = 'export.customers.address-options';

        $this->getJson(route($endpoint, ['country' => 'ID', 'field' => 'city', 'region' => 'Jawa Barat', 'q' => 'Bekasi']))
            ->assertOk()->assertJsonFragment(['Kabupaten Bekasi'])->assertJsonFragment(['Kota Bekasi']);
        $this->getJson(route($endpoint, ['country' => 'ID', 'field' => 'district', 'region' => 'Jawa Barat',
            'city' => 'Kabupaten Bekasi', 'q' => 'Cikarang']))->assertOk()->assertJsonFragment(['Cikarang Selatan']);
        $this->getJson(route($endpoint, ['country' => 'ID', 'field' => 'district', 'region' => 'Jawa Barat',
            'city' => 'Kota Bekasi', 'q' => 'Cikarang']))->assertExactJson([]);
        $this->getJson(route($endpoint, ['country' => 'US', 'field' => 'city', 'region' => 'Massachusetts', 'q' => 'Bos']))
            ->assertOk()->assertJsonFragment(['Boston']);

        $this->actingAs(User::factory()->create(['role' => 'export_operator']));
        $this->getJson(route($endpoint, ['country' => 'ID', 'field' => 'region']))->assertForbidden();
    }
}
