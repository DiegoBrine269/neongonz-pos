<?php

use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

function validCustomerPayload(array $overrides = []): array
{
    return array_merge([
        'first_name' => 'Ana',
        'last_name' => 'López',
        'email' => 'ana@example.com',
        'phone' => '5512345678',
    ], $overrides);
}

it('rechaza peticiones sin token', function () {
    $this->getJson('/api/customers')->assertUnauthorized();
    $this->postJson('/api/customers', [])->assertUnauthorized();
});

describe('con sesión', function () {
    beforeEach(function () {
        Sanctum::actingAs(User::factory()->create());
    });

    describe('GET /api/customers', function () {
        it('lista los clientes ordenados por nombre y apellido', function () {
            Customer::factory()->create(['first_name' => 'Zoe', 'last_name' => 'Ruiz']);
            Customer::factory()->create(['first_name' => 'Ana', 'last_name' => 'Torres']);
            Customer::factory()->create(['first_name' => 'Ana', 'last_name' => 'Báez']);

            $this->getJson('/api/customers')
                ->assertOk()
                ->assertJsonCount(3)
                ->assertJsonPath('0.last_name', 'Báez')
                ->assertJsonPath('1.last_name', 'Torres')
                ->assertJsonPath('2.first_name', 'Zoe')
                ->assertJsonStructure([['id', 'first_name', 'last_name', 'email', 'phone']]);
        });

        it('filtra con ?search= por nombre, apellido, correo o teléfono', function () {
            Customer::factory()->create(['first_name' => 'Ana', 'email' => 'ana@x.com']);
            Customer::factory()->create(['last_name' => 'Anaya', 'email' => 'b@x.com']);
            Customer::factory()->create(['first_name' => 'Luis', 'last_name' => 'Pérez', 'email' => 'luis@x.com', 'phone' => '5599990000']);

            $this->getJson('/api/customers?search=ana')->assertOk()->assertJsonCount(2);
            $this->getJson('/api/customers?search=9999')->assertOk()->assertJsonCount(1)
                ->assertJsonPath('0.first_name', 'Luis');
        });

        it('busca el teléfono por dígitos, sin importar espacios o guiones', function () {
            Customer::factory()->create(['first_name' => 'Rosa', 'phone' => '55 7777-8888']);
            Customer::factory()->create(['first_name' => 'Luis', 'phone' => '5533334444']);

            // Guardado con separadores, buscado sin ellos, y al revés
            $this->getJson('/api/customers?search=557777')->assertJsonCount(1)
                ->assertJsonPath('0.first_name', 'Rosa');
            $this->getJson('/api/customers?search='.urlencode('(55) 3333-44'))->assertJsonCount(1)
                ->assertJsonPath('0.first_name', 'Luis');
            $this->getJson('/api/customers?search=5599')->assertJsonCount(0);
        });

        it('combina nombre y teléfono en cualquier orden', function () {
            Customer::factory()->create(['first_name' => 'Ana', 'last_name' => 'López', 'phone' => '5511112222']);
            Customer::factory()->create(['first_name' => 'Ana', 'last_name' => 'Ruiz', 'phone' => '5533334444']);

            $this->getJson('/api/customers?search='.urlencode('lópez ana'))->assertJsonCount(1)
                ->assertJsonPath('0.last_name', 'López');
            $this->getJson('/api/customers?search='.urlencode('ana 5533'))->assertJsonCount(1)
                ->assertJsonPath('0.last_name', 'Ruiz');
        });

        it('busca sin distinguir tildes ni mayúsculas', function () {
            Customer::factory()->create(['first_name' => 'José', 'last_name' => 'Núñez']);
            Customer::factory()->create(['first_name' => 'Joel', 'last_name' => 'Ruiz']);

            $this->getJson('/api/customers?search=jose')->assertJsonCount(1)->assertJsonPath('0.first_name', 'José');
            $this->getJson('/api/customers?search='.urlencode('NUNEZ'))->assertJsonCount(1);
        });
    });

    describe('POST /api/customers', function () {
        it('crea un cliente', function () {
            $this->postJson('/api/customers', validCustomerPayload())
                ->assertCreated()
                ->assertJsonPath('first_name', 'Ana')
                ->assertJsonPath('email', 'ana@example.com');

            $this->assertDatabaseHas('customers', ['email' => 'ana@example.com', 'phone' => '5512345678']);
        });

        it('acepta el correo vacío', function () {
            $this->postJson('/api/customers', validCustomerPayload(['email' => null]))
                ->assertCreated()
                ->assertJsonPath('email', null);

            // Vacío en un formulario también cuenta como sin correo
            $this->postJson('/api/customers', validCustomerPayload(['email' => '  ', 'phone' => '5500000000']))
                ->assertCreated()
                ->assertJsonPath('email', null);
        });

        it('permite varios clientes sin correo', function () {
            Customer::factory()->create(['email' => null]);

            $this->postJson('/api/customers', validCustomerPayload(['email' => null]))->assertCreated();

            expect(Customer::whereNull('email')->count())->toBe(2);
        });

        it('exige el teléfono', function (?string $phone) {
            $this->postJson('/api/customers', validCustomerPayload(['phone' => $phone]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['phone']);
        })->with(['null' => [null], 'vacío' => [''], 'espacios' => ['   ']]);

        it('guarda el correo en minúsculas y sin espacios', function () {
            $this->postJson('/api/customers', validCustomerPayload(['email' => '  Ana@Example.COM ']))
                ->assertCreated()
                ->assertJsonPath('email', 'ana@example.com');
        });

        it('valida campos obligatorios', function () {
            $this->postJson('/api/customers', [])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['first_name', 'last_name', 'phone'])
                ->assertJsonMissingValidationErrors(['email']);
        });

        it('valida formato de correo', function () {
            $this->postJson('/api/customers', validCustomerPayload(['email' => 'no-es-correo']))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['email']);
        });

        it('guarda el teléfono sin espacios y solo los últimos 10 dígitos', function (string $phone) {
            $this->postJson('/api/customers', validCustomerPayload(['phone' => $phone]))
                ->assertCreated()
                ->assertJsonPath('phone', '5512345678');

            $this->assertDatabaseHas('customers', ['phone' => '5512345678']);
        })->with([
            'con espacios' => ['55 1234 5678'],
            'con guiones y paréntesis' => ['(55) 1234-5678'],
            'con +52' => ['+52 55 1234 5678'],
            'con 52 pegado' => ['525512345678'],
            'con +52 1 (celular antiguo)' => ['+52 1 55 1234 5678'],
        ]);

        it('rechaza un teléfono con menos de 10 dígitos', function () {
            $this->postJson('/api/customers', validCustomerPayload(['phone' => '55 1234 567']))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['phone' => 'El teléfono debe tener al menos 10 dígitos.']);

            // Sin dígitos queda vacío: "obligatorio"
            $this->postJson('/api/customers', validCustomerPayload(['phone' => 'abc']))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['phone']);
        });

        it('no permite correo duplicado, sin importar mayúsculas', function () {
            Customer::factory()->create(['email' => 'ana@example.com']);

            $this->postJson('/api/customers', validCustomerPayload(['email' => 'ANA@example.com']))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['email']);
        });

        it('no permite un teléfono que ya tiene otro cliente, aunque se capture con otro formato', function (string $phone) {
            Customer::factory()->create(['phone' => '5512345678']);

            $this->postJson('/api/customers', validCustomerPayload(['email' => null, 'phone' => $phone]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['phone' => 'Ya hay un cliente con este teléfono.']);

            expect(Customer::count())->toBe(1);
        })->with(['igual' => ['5512345678'], 'con formato' => ['55 1234-5678'], 'con lada' => ['+52 55 1234 5678']]);

        it('la base de datos también rechaza teléfonos repetidos', function () {
            Customer::factory()->create(['phone' => '5512345678']);

            expect(fn () => Customer::factory()->create(['phone' => '5512345678']))
                ->toThrow(UniqueConstraintViolationException::class);
        });
    });

    describe('GET /api/customers/{id}', function () {
        it('muestra un cliente', function () {
            $customer = Customer::factory()->create();

            $this->getJson("/api/customers/{$customer->id}")
                ->assertOk()
                ->assertJsonPath('id', $customer->id)
                ->assertJsonPath('email', $customer->email);
        });

        it('responde 404 si no existe', function () {
            $this->getJson('/api/customers/999')->assertNotFound();
        });
    });

    describe('PUT /api/customers/{id}', function () {
        it('actualiza un cliente conservando su propio correo', function () {
            $customer = Customer::factory()->create(['email' => 'ana@example.com']);

            $this->putJson("/api/customers/{$customer->id}", validCustomerPayload(['first_name' => 'Ana María']))
                ->assertOk()
                ->assertJsonPath('first_name', 'Ana María')
                ->assertJsonPath('email', 'ana@example.com');
        });

        it('exige todos los campos obligatorios', function () {
            $customer = Customer::factory()->create();

            $this->putJson("/api/customers/{$customer->id}", ['first_name' => 'Solo nombre'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['last_name', 'phone'])
                ->assertJsonMissingValidationErrors(['email']);
        });

        it('puede quitar el correo, pero no el teléfono', function () {
            $customer = Customer::factory()->create(['email' => 'ana@example.com']);

            $this->patchJson("/api/customers/{$customer->id}", ['email' => null])
                ->assertOk()
                ->assertJsonPath('email', null);

            $this->patchJson("/api/customers/{$customer->id}", ['phone' => null])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['phone']);
        });

        it('no permite tomar el correo de otro cliente', function () {
            Customer::factory()->create(['email' => 'ocupado@example.com']);
            $customer = Customer::factory()->create();

            $this->putJson("/api/customers/{$customer->id}", validCustomerPayload(['email' => 'ocupado@example.com']))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['email']);
        });

        it('conserva su propio teléfono pero no puede tomar el de otro cliente', function () {
            Customer::factory()->create(['phone' => '5599990000']);
            $customer = Customer::factory()->create(['phone' => '5512345678', 'email' => 'ana@example.com']);

            $this->putJson("/api/customers/{$customer->id}", validCustomerPayload(['first_name' => 'Ana María']))
                ->assertOk();
            $this->patchJson("/api/customers/{$customer->id}", ['phone' => '55 9999 0000'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['phone' => 'Ya hay un cliente con este teléfono.']);
            expect($customer->refresh()->phone)->toBe('5512345678');
        });
    });

    describe('PATCH /api/customers/{id}', function () {
        it('permite actualizar un solo campo', function () {
            $customer = Customer::factory()->create();

            $this->patchJson("/api/customers/{$customer->id}", ['phone' => '5500000000'])
                ->assertOk()
                ->assertJsonPath('phone', '5500000000')
                ->assertJsonPath('email', $customer->email);
        });

        it('al editar también normaliza el teléfono', function () {
            $customer = Customer::factory()->create();

            $this->patchJson("/api/customers/{$customer->id}", ['phone' => '+52 (55) 9876-5432'])
                ->assertOk()
                ->assertJsonPath('phone', '5598765432');

            $this->patchJson("/api/customers/{$customer->id}", ['phone' => '987'])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['phone']);
        });
    });

    describe('migración de teléfonos', function () {
        it('normaliza los teléfonos que ya estaban guardados', function () {
            $id = fn (string $phone) => DB::table('customers')->insertGetId([
                'first_name' => 'A', 'last_name' => 'B', 'phone' => $phone,
            ]);
            $withCode = $id('+52 55 1234 5678');
            $spaces = $id('55 7777-8888');
            $clean = $id('5511112222');

            (require database_path('migrations/2026_12_07_000002_normalize_customer_phones.php'))->up();

            expect(DB::table('customers')->orderBy('id')->pluck('phone', 'id')->all())->toBe([
                $withCode => '5512345678', $spaces => '5577778888', $clean => '5511112222',
            ]);
        });

        it('el teléfono único se agrega solo si no hay repetidos, y si los hay los lista', function () {
            $migration = require database_path('migrations/2026_12_21_000001_make_customer_phone_unique.php');
            $migration->down();
            $insert = fn (string $phone) => DB::table('customers')->insert(['first_name' => 'A', 'last_name' => 'B', 'phone' => $phone]);
            $insert('5512345678');
            $insert('5512345678');
            $insert('5599990000');

            expect(fn () => $migration->up())
                ->toThrow(RuntimeException::class, 'Hay teléfonos repetidos en customers: 5512345678 (2 clientes)');

            DB::table('customers')->where('phone', '5512345678')->limit(1)->delete();
            $migration->up();

            expect(fn () => $insert('5599990000'))->toThrow(UniqueConstraintViolationException::class);
        });
    });

    describe('DELETE /api/customers/{id}', function () {
        it('elimina un cliente sin cotizaciones', function () {
            $customer = Customer::factory()->create();

            $this->deleteJson("/api/customers/{$customer->id}")->assertNoContent();

            $this->assertModelMissing($customer);
        });

        it('no elimina un cliente que tiene cotizaciones', function () {
            $customer = Customer::factory()->create();

            // Cuando exista OrderFactory, se reemplaza por Order::factory()->for($customer)
            $statusId = DB::table('order_statuses')->insertGetId(['name' => 'En curso']);
            DB::table('orders')->insert([
                'customer_id' => $customer->id, 'order_status_id' => $statusId,
                'order_date' => now()->toDateString(), 'total' => 1,
            ]);

            $this->deleteJson("/api/customers/{$customer->id}")
                ->assertStatus(409)
                ->assertJsonPath('message', fn ($m) => str_contains($m, 'cotizaciones'));

            $this->assertModelExists($customer);
        });
    });
});
