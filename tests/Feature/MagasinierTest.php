<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Material;
use App\Models\MaterialPrice;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\User;
use App\Models\Warehouse;

/**
 * Rôle magasinier (périmètre limité aux dépôts assignés) et contrôles de
 * permissions côté serveur sur les dépôts et mouvements de stock.
 */
class MagasinierTest extends RecetteTestCase
{
    private function actAs(User $user, Company $company): void
    {
        $this->actingAs($user);
        session(['company_id' => $company->id]);
        setPermissionsTeamId($company->id);
    }

    private function movement(Company $company, Warehouse $wh, string $item): StockMovement
    {
        return StockMovement::create([
            'company_id' => $company->id, 'warehouse_id' => $wh->id, 'item_name' => $item,
            'unit' => 'sac', 'type' => 'entree', 'quantity' => 10, 'unit_cost' => 0,
            'movement_date' => now()->toDateString(), 'created_by' => auth()->id(),
        ]);
    }

    /** @return array{0: Company, 1: User, 2: Warehouse, 3: Warehouse} */
    private function setUpMagasinier(): array
    {
        $company = $this->makeCompany();
        $this->actingAsCompanyUser($company, 'admin');
        $mine  = Warehouse::create(['company_id' => $company->id, 'name' => 'Dépôt Nord']);
        $other = Warehouse::create(['company_id' => $company->id, 'name' => 'Dépôt Sud']);

        $magasinier = $this->makeUser($company, 'magasinier');
        $magasinier->managedWarehouses()->sync([$mine->id]);
        $this->actAs($magasinier, $company);

        return [$company, $magasinier, $mine, $other];
    }

    public function test_magasinier_ne_voit_que_ses_depots_et_mouvements(): void
    {
        [$company, , $mine, $other] = $this->setUpMagasinier();
        $this->movement($company, $mine, 'Ciment Nord');
        $this->movement($company, $other, 'Fer Sud');

        $this->get(route('warehouses.index'))->assertOk()->assertSee('Dépôt Nord')->assertDontSee('Dépôt Sud');
        $this->get(route('stock-movements.index'))->assertOk()->assertSee('Ciment Nord')->assertDontSee('Fer Sud');
        $this->get(route('stock.dashboard'))->assertOk()->assertSee('Ciment Nord')->assertDontSee('Fer Sud');

        $csv = $this->get(route('stock.export'))->assertOk()->getContent();
        $this->assertStringContainsString('Ciment Nord', $csv);
        $this->assertStringNotContainsString('Fer Sud', $csv);
    }

    public function test_magasinier_mouvemente_son_depot_mais_pas_un_autre(): void
    {
        [, , $mine, $other] = $this->setUpMagasinier();
        $payload = ['item_name' => 'Ciment', 'unit' => 'sac', 'type' => 'entree', 'quantity' => 5, 'movement_date' => now()->toDateString()];

        $this->post(route('stock-movements.store'), $payload + ['warehouse_id' => $mine->id])->assertRedirect();
        $this->post(route('stock-movements.store'), $payload + ['warehouse_id' => $other->id])->assertForbidden();

        $this->assertSame(1, StockMovement::where('warehouse_id', $mine->id)->count());
        $this->assertSame(0, StockMovement::where('warehouse_id', $other->id)->count());
    }

    public function test_magasinier_peut_transferer_vers_un_autre_depot(): void
    {
        [, , $mine, $other] = $this->setUpMagasinier();

        $this->post(route('stock-movements.store'), [
            'warehouse_id' => $mine->id, 'destination_warehouse_id' => $other->id,
            'item_name' => 'Ciment', 'unit' => 'sac', 'type' => 'transfert', 'quantity' => 3,
            'movement_date' => now()->toDateString(),
        ])->assertRedirect();

        $this->assertSame(1, StockMovement::where('warehouse_id', $other->id)->where('type', 'entree')->count());
    }

    public function test_magasinier_ne_peut_ni_consulter_ni_supprimer_hors_perimetre(): void
    {
        [$company, , $mine, $other] = $this->setUpMagasinier();
        $foreign = $this->movement($company, $other, 'Fer Sud');
        $own     = $this->movement($company, $mine, 'Ciment Nord');

        $this->get(route('stock-movements.show', $foreign))->assertForbidden();
        $this->get(route('stock-movements.show', $own))->assertOk();
        // Pas de permission stock.delete, même sur son propre dépôt
        $this->delete(route('stock-movements.destroy', $own))->assertForbidden();
        // Ni gestion des dépôts
        $this->get(route('warehouses.create'))->assertForbidden();
        $this->get(route('warehouses.edit', $mine))->assertForbidden();
        $this->delete(route('warehouses.destroy', $mine))->assertForbidden();
    }

    public function test_role_sans_permission_stock_est_refuse_cote_serveur(): void
    {
        $company = $this->makeCompany();
        $this->actingAsCompanyUser($company, 'comptable');
        $wh = Warehouse::create(['company_id' => $company->id, 'name' => 'Dépôt']);

        $this->get(route('stock-movements.index'))->assertForbidden();
        $this->get(route('stock.dashboard'))->assertForbidden();
        $this->get(route('stock.export'))->assertForbidden();
        $this->get(route('warehouses.index'))->assertForbidden();
        $this->post(route('stock-movements.store'), [
            'warehouse_id' => $wh->id, 'item_name' => 'X', 'unit' => 'u', 'type' => 'entree',
            'quantity' => 1, 'movement_date' => now()->toDateString(),
        ])->assertForbidden();
    }

    public function test_depot_d_une_autre_societe_refuse(): void
    {
        $company = $this->makeCompany();
        $this->actingAsCompanyUser($company, 'admin');
        $foreignWh = Warehouse::create(['company_id' => $this->makeCompany()->id, 'name' => 'Autre société']);

        $this->post(route('stock-movements.store'), [
            'warehouse_id' => $foreignWh->id, 'item_name' => 'X', 'unit' => 'u', 'type' => 'entree',
            'quantity' => 1, 'movement_date' => now()->toDateString(),
        ])->assertSessionHasErrors('warehouse_id');
    }

    public function test_admin_assigne_des_depots_a_un_magasinier(): void
    {
        $company = $this->makeCompany();
        $this->actingAsCompanyUser($company, 'admin');
        $this->makeUser($company, 'magasinier'); // garantit l'existence du rôle
        $this->actingAsCompanyUser($company, 'admin');
        $wh = Warehouse::create(['company_id' => $company->id, 'name' => 'Dépôt Nord']);

        $this->post(route('users.store'), [
            'name' => 'Rabe', 'email' => 'rabe@test.local',
            'password' => 'password123', 'password_confirmation' => 'password123',
            'role' => 'magasinier', 'warehouse_ids' => [$wh->id],
        ])->assertRedirect(route('users.index'));

        $user = User::where('email', 'rabe@test.local')->first();
        $this->assertSame([$wh->id], $user->managedWarehouses()->pluck('warehouses.id')->all());

        // Changement de rôle : les dépôts assignés sont retirés
        $this->put(route('users.update', $user), [
            'name' => 'Rabe', 'email' => 'rabe@test.local', 'role' => 'operateur',
        ])->assertRedirect(route('users.index'));
        $this->assertSame(0, $user->managedWarehouses()->count());
    }

    public function test_magasinier_ne_voit_aucun_prix(): void
    {
        [$company, , $mine] = $this->setUpMagasinier();
        $material = Material::create(['company_id' => $company->id, 'name' => 'Ciment Prix', 'unit' => 'sac', 'is_active' => true]);
        MaterialPrice::create(['company_id' => $company->id, 'material_id' => $material->id,
            'unit_price' => 32987, 'effective_date' => now()->toDateString()]);
        $mv = StockMovement::create([
            'company_id' => $company->id, 'warehouse_id' => $mine->id, 'material_id' => $material->id,
            'item_name' => 'Ciment Prix', 'unit' => 'sac', 'type' => 'entree', 'quantity' => 2, 'unit_cost' => 41753,
            'movement_date' => now()->toDateString(), 'created_by' => auth()->id(),
        ]);
        $project = Project::create(['company_id' => $company->id, 'client_id' => $this->makeClient($company)->id, 'name' => 'Chantier Prix']);
        $po = PurchaseOrder::create([
            'company_id' => $company->id, 'project_id' => $project->id, 'warehouse_id' => $mine->id,
            'created_by' => auth()->id(), 'order_date' => now()->toDateString(), 'tva_rate' => 20, 'status' => 'valide',
        ]);
        $po->items()->create(['material_id' => $material->id, 'description' => 'Ciment Prix', 'quantity' => 3, 'unit' => 'sac', 'unit_price' => 52619]);
        $po->update(['total_ht' => 157857, 'total_ttc' => 189428.4]);

        $this->get(route('dashboard'))->assertRedirect(route('stock.dashboard'));
        $this->get(route('materials.index'))->assertOk()->assertSee('Ciment Prix')->assertDontSee('32 987');
        $this->get(route('materials.show', $material))->assertOk()->assertDontSee('32 987');
        $this->get(route('stock-movements.index'))->assertOk()->assertSee('Ciment Prix')->assertDontSee('41 753')->assertDontSee('83 506');
        $this->get(route('stock-movements.show', $mv))->assertOk()->assertDontSee('41 753');
        $this->get(route('stock-movements.create'))->assertOk()->assertDontSee('32987')->assertDontSee('unit_cost');
        $this->get(route('purchase-orders.index'))->assertOk()->assertDontSee('189 428');
        $this->get(route('purchase-orders.show', $po))->assertOk()->assertSee('Ciment Prix')
            ->assertDontSee('52 619')->assertDontSee('157 857')->assertDontSee('189 428');

        $this->assertStringNotContainsString('41753', $this->get(route('stock.export'))->getContent());
        $this->assertStringNotContainsString('32987', $this->get(route('materials.export'))->streamedContent());

        $this->post(route('materials.prices.store', $material), ['unit_price' => 1, 'effective_date' => now()->toDateString()])
            ->assertForbidden();
    }

    public function test_mouvement_saisi_par_le_magasinier_valorise_au_prix_courant(): void
    {
        [$company, , $mine] = $this->setUpMagasinier();
        $material = Material::create(['company_id' => $company->id, 'name' => 'Fer 10', 'unit' => 'barre', 'is_active' => true]);
        MaterialPrice::create(['company_id' => $company->id, 'material_id' => $material->id,
            'unit_price' => 25000, 'effective_date' => now()->toDateString()]);

        // Un prix envoyé malgré tout par le magasinier est ignoré
        $this->post(route('stock-movements.store'), [
            'warehouse_id' => $mine->id, 'material_id' => $material->id, 'item_name' => 'Fer 10', 'unit' => 'barre',
            'type' => 'entree', 'quantity' => 4, 'unit_cost' => 1, 'movement_date' => now()->toDateString(),
        ])->assertRedirect();

        $this->assertEquals(25000, (float) StockMovement::where('material_id', $material->id)->value('unit_cost'));
    }

    public function test_admin_voit_toujours_les_prix(): void
    {
        $company = $this->makeCompany();
        $this->actingAsCompanyUser($company, 'admin');
        $material = Material::create(['company_id' => $company->id, 'name' => 'Ciment Admin', 'unit' => 'sac', 'is_active' => true]);
        MaterialPrice::create(['company_id' => $company->id, 'material_id' => $material->id,
            'unit_price' => 32987, 'effective_date' => now()->toDateString()]);

        $this->get(route('materials.index'))->assertOk()->assertSee('32 987');
        $this->get(route('materials.show', $material))->assertOk()->assertSee('32 987');
        $this->get(route('dashboard'))->assertOk();
    }
}
