<?php

namespace Tests\Feature;

use App\Models\{ExportCustomer, User};
use App\Services\ExportCustomerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExportCustomerWarehouseAddressTest extends TestCase
{
    use RefreshDatabase;

    public function test_address_accepts_manual_country_and_enforces_200_characters(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $url = route('export.customers.store');
        $data = ['code' => 'WAREHOUSE-US', 'name' => 'US Customer'];
        $this->postJson($url, $data)->assertUnprocessable()->assertJsonValidationErrors('warehouse_address');
        $this->postJson($url, $data + ['warehouse_address' => ['text' => '123 Example Road']])
            ->assertUnprocessable()->assertJsonValidationErrors('warehouse_address.country');

        $text = "123 Example Road\n02108 ".str_repeat('倉', 177);
        $address = ['country' => 'United States of America', 'text' => $text];
        $this->assertSame(200, mb_strlen($text));
        $this->postJson($url, $data + ['warehouse_address' => array_replace($address, ['text' => $text.'倉'])])
            ->assertUnprocessable()->assertJsonValidationErrors('warehouse_address.text');
        $this->assertDatabaseCount('export_customers', 0);

        $this->post($url, $data + ['warehouse_address' => array_replace($address, ['text' => str_replace("\n", "\r\n", $text)])])
            ->assertRedirect(route('export.customers.index'));
        $customer = ExportCustomer::sole();
        $this->assertTrue($customer->is_active);
        $this->assertEquals($address, $customer->warehouse_address);
        $this->get(route('export.customers.index'))->assertOk()->assertSee('123 Example Road')->assertSee($address['country']);
        $this->get(route('export.customers.edit', $customer))->assertOk()->assertSee('02108')->assertSee('200 / 200 karakter')
            ->assertSee('data-address-limit="200"', false)->assertDontSee('Pilih negara')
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

        $address = ['country' => 'Hong Kong', 'text' => '示例大廈 5 樓, Kwun Tong Industrial Area, Kowloon'];
        $this->put($url, $data + ['warehouse_address' => $address])
            ->assertRedirect(route('export.customers.index'));
        $this->assertEquals($address, $customer->fresh()->warehouse_address);
        $this->assertTrue($customer->fresh()->is_active);
        $this->get(route('export.customers.index'))->assertOk()->assertDontSee('Alamat belum lengkap');
    }

    public function test_legacy_address_prefills_all_fields_without_truncation_and_can_be_replaced(): void
    {
        $this->withoutVite();
        $this->actingAs(User::factory()->create(['role' => 'admin']));
        $address = [
            'country' => 'US', 'line_1' => str_repeat('Warehouse ', 22).'Entrance',
            'line_2' => 'Unit 12', 'city' => 'Boston', 'region' => 'MA', 'postal_code' => '02108',
        ];
        $customer = ExportCustomer::create([
            'code' => 'LEGACY-ADDR', 'name' => 'Legacy Customer', 'is_active' => true,
            'revision' => 1, 'warehouse_address' => $address,
        ]);
        $text = $address['line_1']."\nUnit 12\nBoston\nMA 02108";
        $this->get(route('export.customers.edit', $customer))->assertOk()
            ->assertSee('Amerika Serikat')->assertSee($text)->assertSee('Alamat lama tetap tersimpan.');

        $url = route('export.customers.update', $customer);
        $data = ['code' => $customer->code, 'name' => $customer->name, 'revision' => 1];
        $manualAddress = ['country' => 'Amerika Serikat', 'text' => $text];
        $this->putJson($url, $data + ['warehouse_address' => array_replace($manualAddress, ['text' => $text.'!'])])
            ->assertUnprocessable()->assertJsonValidationErrors('warehouse_address.text');
        $this->put($url, $data + ['warehouse_address' => $manualAddress])->assertRedirect(route('export.customers.index'));
        $this->assertEquals($address, $customer->fresh()->warehouse_address);

        $data['revision'] = 2;
        $manualAddress['text'] = '123 Example Road, Unit 12, Boston, MA 02108';
        $this->put($url, $data + ['warehouse_address' => $manualAddress])->assertRedirect(route('export.customers.index'));
        $this->assertEquals($manualAddress, $customer->fresh()->warehouse_address);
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
