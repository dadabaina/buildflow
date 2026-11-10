<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Expense;
use App\Models\Material;
use App\Models\Project;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\SupplyRequest;
use App\Models\User;
use App\Models\Warehouse;

/**
 * Circuit d'approvisionnement : demande → approbation → bon de commande →
 * réception (entrée en stock) → dépense, avec les contrôles d'accès.
 */
class ProcurementTest extends RecetteTestCase
{
    private Company $company;
    private User $admin;
    private Project $project;
    private Supplier $supplier;
    private Warehouse $warehouse;
    private Material $ciment;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company   = $this->makeCompany();
        $this->admin     = $this->actingAsCompanyUser($this->company, 'admin');
        $this->project   = Project::create(['company_id' => $this->company->id, 'client_id' => $this->makeClient($this->company)->id, 'name' => 'Villa Ivandry']);
        $this->supplier  = Supplier::create(['company_id' => $this->company->id, 'name' => 'Quincaillerie Centrale']);
        $this->warehouse = Warehouse::create(['company_id' => $this->company->id, 'name' => 'Dépôt Nord']);
        $this->ciment    = Material::create(['company_id' => $this->company->id, 'name' => 'Ciment CPA 42.5', 'unit' => 'sac', 'is_active' => true]);
    }

    private function actAs(User $user): void
    {
        $this->actingAs($user);
        session(['company_id' => $this->company->id]);
        setPermissionsTeamId($this->company->id);
    }

    private function makePo(array $items, string $status = 'valide'): PurchaseOrder
    {
        $this->post(route('purchase-orders.store'), [
            'project_id' => $this->project->id, 'supplier_id' => $this->supplier->id, 'warehouse_id' => $this->warehouse->id,
            'order_date' => now()->toDateString(), 'tva_rate' => 20, 'items' => $items,
        ])->assertRedirect(route('purchase-orders.index'));
        $po = PurchaseOrder::latest('id')->first();
        if ($status === 'valide') {
            $this->patch(route('purchase-orders.status', $po), ['status' => 'valide'])->assertSessionHas('success');
        }
        return $po->fresh();
    }

    private function stockOf(Material $material, Warehouse $warehouse): float
    {
        return (float) StockMovement::where('material_id', $material->id)->where('warehouse_id', $warehouse->id)
            ->selectRaw('SUM(' . StockMovement::BALANCE_SQL . ') as b')->value('b');
    }

    /** Parcours complet : chef de chantier → approbation → BC → réceptions partielles → dépenses sans doublon. */
    public function test_circuit_complet_demande_commande_reception_depense(): void
    {
        $chef = $this->makeUser($this->company, 'chef_chantier');
        $chef->managedProjects()->sync([$this->project->id]);
        $magasinier = $this->makeUser($this->company, 'magasinier');
        $magasinier->managedWarehouses()->sync([$this->warehouse->id]);

        // 1. Le chef de chantier demande 100 sacs + du transport, et soumet
        $this->actAs($chef);
        $this->post(route('supply-requests.store'), [
            'project_id' => $this->project->id, 'warehouse_id' => $this->warehouse->id, 'priority' => 'urgente', 'action' => 'submit',
            'items' => [
                ['material_id' => $this->ciment->id, 'description' => 'Ciment CPA 42.5', 'quantity' => 100, 'unit' => 'sac'],
                ['description' => 'Transport', 'quantity' => 1, 'unit' => 'forfait'],
            ],
        ])->assertRedirect();
        $sr = SupplyRequest::first();
        $this->assertSame('soumise', $sr->status);
        $this->assertStringStartsWith('DA-', $sr->reference);
        // Les approbateurs sont notifiés
        $this->assertSame(1, $this->admin->notifications()->count());
        // Le chef ne peut pas approuver sa propre demande
        $this->post(route('supply-requests.approve', $sr))->assertForbidden();

        // 2. L'admin approuve : un BC brouillon est créé automatiquement avec toutes les lignes
        $this->actAs($this->admin);
        $po = null;
        $resp = $this->post(route('supply-requests.approve', $sr));
        $po = PurchaseOrder::first();
        $resp->assertRedirect(route('purchase-orders.edit', $po));
        $this->assertSame('brouillon', $po->status);
        $this->assertNull($po->supplier_id, 'Fournisseur choisi ensuite par l\'acheteur');
        $this->assertSame($sr->id, $po->supply_request_id);
        $this->assertSame($this->warehouse->id, $po->warehouse_id);
        $this->assertCount(2, $po->items);
        $this->assertSame('commandee', $sr->fresh()->status, 'Tout est commandé : la demande passe en « commandée »');

        // Validation impossible sans fournisseur
        $this->patch(route('purchase-orders.status', $po), ['status' => 'valide'])->assertSessionHas('error');

        // L'acheteur complète le brouillon (fournisseur, prix) puis valide
        [$ligneCiment, $ligneTransport] = $sr->items;
        $this->put(route('purchase-orders.update', $po), [
            'project_id' => $this->project->id, 'supplier_id' => $this->supplier->id, 'warehouse_id' => $this->warehouse->id,
            'order_date' => now()->toDateString(), 'tva_rate' => 20,
            'items' => [
                ['material_id' => $this->ciment->id, 'supply_request_item_id' => $ligneCiment->id, 'description' => 'Ciment CPA 42.5', 'quantity' => 100, 'unit' => 'sac', 'unit_price' => 30000],
                ['supply_request_item_id' => $ligneTransport->id, 'description' => 'Transport', 'quantity' => 1, 'unit' => 'forfait', 'unit_price' => 50000],
            ],
        ])->assertRedirect(route('purchase-orders.show', $po));
        $this->patch(route('purchase-orders.status', $po), ['status' => 'valide'])->assertSessionHas('success');
        $po->refresh();

        // 3. Le magasinier réceptionne 60 sacs + le transport
        $this->actAs($magasinier);
        $this->get(route('purchase-orders.receive', $po))->assertOk();
        [$poCiment, $poTransport] = $po->items;
        $this->post(route('purchase-orders.receive.store', $po), [
            'reception_date' => now()->toDateString(), 'warehouse_id' => $this->warehouse->id, 'delivery_note_ref' => 'BL-001',
            'quantities' => [$poCiment->id => 60, $poTransport->id => 1],
        ])->assertRedirect(route('purchase-orders.show', $po));

        $this->assertSame('partiellement_livre', $po->fresh()->status);
        $this->assertEquals(60, $this->stockOf($this->ciment, $this->warehouse));
        $this->assertEquals(60, (float) $this->ciment->fresh()->stock_quantity, 'Stock du matériau recalculé');
        // Le transport (hors stock) ne crée pas de mouvement
        $this->assertSame(1, StockMovement::where('warehouse_id', $this->warehouse->id)->count());
        $this->assertSame(1, $chef->notifications()->where('type', \App\Notifications\SupplyRequestDelivered::class)->count());

        // 4. Dépense sur la livraison partielle, puis reliquat, puis nouvelle dépense sans doublon
        $this->actAs($this->admin);
        $this->post(route('purchase-orders.convert-expense', $po))->assertSessionHas('success');
        $this->assertEquals(60 * 30000 + 50000, (float) Expense::where('purchase_order_id', $po->id)->sum('total_amount'));

        $this->post(route('purchase-orders.receive.store', $po), [
            'reception_date' => now()->toDateString(), 'warehouse_id' => $this->warehouse->id,
            'quantities' => [$poCiment->id => 40],
        ])->assertRedirect();
        $this->assertSame('livre', $po->fresh()->status);
        $this->assertEquals(100, $this->stockOf($this->ciment, $this->warehouse));

        $this->post(route('purchase-orders.convert-expense', $po))->assertSessionHas('success');
        $this->post(route('purchase-orders.convert-expense', $po))->assertSessionHas('error');
        $this->assertEquals(100 * 30000 + 50000, (float) Expense::where('purchase_order_id', $po->id)->sum('total_amount'),
            'Aucune dépense en double');
    }

    /** L'approbateur ajuste une demande soumise (retire une ligne, réduit une quantité) puis l'approuve. */
    public function test_approbateur_ajuste_la_demande_avant_approbation(): void
    {
        $chef = $this->makeUser($this->company, 'chef_chantier');
        $chef->managedProjects()->sync([$this->project->id]);
        $sr = SupplyRequest::create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'requested_by' => $chef->id, 'status' => 'soumise', 'priority' => 'normale']);
        $sr->items()->create(['material_id' => $this->ciment->id, 'description' => 'Ciment', 'quantity' => 100, 'unit' => 'sac']);
        $sr->items()->create(['description' => 'Gravier', 'quantity' => 5, 'unit' => 'm3']);

        // Le demandeur ne peut plus modifier une demande soumise
        $this->actAs($chef);
        $this->get(route('supply-requests.edit', $sr))->assertForbidden();

        // L'approbateur retire le gravier, réduit le ciment à 80, et approuve dans la foulée
        \App\Models\MaterialPrice::create(['company_id' => $this->company->id, 'material_id' => $this->ciment->id,
            'unit_price' => 32000, 'effective_date' => now()->toDateString()]);
        $this->actAs($this->admin);
        $this->get(route('supply-requests.edit', $sr))->assertOk();
        $this->put(route('supply-requests.update', $sr), [
            'project_id' => $this->project->id, 'priority' => 'normale', 'action' => 'approve',
            'items' => [['material_id' => $this->ciment->id, 'description' => 'Ciment', 'quantity' => 80, 'unit' => 'sac']],
        ])->assertRedirect();

        $sr->refresh();
        $this->assertSame('commandee', $sr->status);
        $this->assertCount(1, $sr->items);
        $this->assertTrue($this->project->projectLogs()->where('action', 'da_updated')->exists(), 'Ajustement tracé');

        $po = PurchaseOrder::where('supply_request_id', $sr->id)->first();
        $this->assertCount(1, $po->items);
        $this->assertEquals(80, (float) $po->items->first()->quantity);
        $this->assertEquals(32000, (float) $po->items->first()->unit_price, 'Dernier prix connu proposé');
        $this->assertSame(1, $chef->notifications()->count(), 'Le demandeur est notifié de l\'approbation');
    }

    /** Le BC brouillon reste modifiable : retirer une ligne rend le reste de la demande commandable. */
    public function test_bc_brouillon_modifiable_apres_transformation(): void
    {
        $sr = SupplyRequest::create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'requested_by' => $this->admin->id, 'status' => 'soumise', 'priority' => 'normale']);
        $ciment = $sr->items()->create(['material_id' => $this->ciment->id, 'description' => 'Ciment', 'quantity' => 10, 'unit' => 'sac']);
        $sr->items()->create(['description' => 'Gravier', 'quantity' => 5, 'unit' => 'm3']);

        $this->post(route('supply-requests.approve', $sr));
        $po = PurchaseOrder::where('supply_request_id', $sr->id)->first();
        $this->assertCount(2, $po->items);

        // On ne garde que le ciment (le gravier sera commandé ailleurs)
        $this->put(route('purchase-orders.update', $po), [
            'project_id' => $this->project->id, 'supplier_id' => $this->supplier->id,
            'order_date' => now()->toDateString(), 'tva_rate' => 20,
            'items' => [['material_id' => $this->ciment->id, 'supply_request_item_id' => $ciment->id, 'description' => 'Ciment', 'quantity' => 10, 'unit' => 'sac', 'unit_price' => 30000]],
        ])->assertRedirect(route('purchase-orders.show', $po));

        $this->assertCount(1, $po->fresh()->items);
        $this->assertSame('approuvee', $sr->fresh()->status, 'Le gravier reste à commander');
        $this->get(route('purchase-orders.create', ['supply_request_id' => $sr->id]))->assertOk()->assertSee('Gravier');
    }

    public function test_reception_superieure_au_reste_refusee(): void
    {
        $po = $this->makePo([['material_id' => $this->ciment->id, 'description' => 'Ciment', 'quantity' => 10, 'unit' => 'sac', 'unit_price' => 1000]]);
        $item = $po->items->first();

        $this->post(route('purchase-orders.receive.store', $po), [
            'reception_date' => now()->toDateString(), 'warehouse_id' => $this->warehouse->id,
            'quantities' => [$item->id => 11],
        ])->assertSessionHasErrors("quantities.{$item->id}");

        $this->assertEquals(0, $this->stockOf($this->ciment, $this->warehouse));
        $this->assertSame('valide', $po->fresh()->status);
    }

    public function test_reception_de_materiau_sans_depot_refusee(): void
    {
        $po = $this->makePo([['material_id' => $this->ciment->id, 'description' => 'Ciment', 'quantity' => 10, 'unit' => 'sac', 'unit_price' => 1000]]);

        $this->post(route('purchase-orders.receive.store', $po), [
            'reception_date' => now()->toDateString(), 'warehouse_id' => '',
            'quantities' => [$po->items->first()->id => 5],
        ])->assertSessionHasErrors('warehouse_id');
    }

    public function test_reception_impossible_sur_brouillon(): void
    {
        $po = $this->makePo([['description' => 'Sable', 'quantity' => 5, 'unit_price' => 100]], 'brouillon');
        $this->get(route('purchase-orders.receive', $po))->assertRedirect(route('purchase-orders.show', $po));
    }

    public function test_bc_receptionne_ni_supprimable_ni_annulable_ni_modifiable(): void
    {
        $po = $this->makePo([['material_id' => $this->ciment->id, 'description' => 'Ciment', 'quantity' => 10, 'unit' => 'sac', 'unit_price' => 1000]]);
        $this->post(route('purchase-orders.receive.store', $po), [
            'reception_date' => now()->toDateString(), 'warehouse_id' => $this->warehouse->id,
            'quantities' => [$po->items->first()->id => 4],
        ]);

        $this->delete(route('purchase-orders.destroy', $po))->assertSessionHas('error');
        $this->patch(route('purchase-orders.status', $po), ['status' => 'annule'])->assertSessionHas('error');
        $this->get(route('purchase-orders.edit', $po))->assertSessionHas('error');
        $this->assertNotNull(PurchaseOrder::find($po->id));

        // Clôture du reliquat possible
        $this->patch(route('purchase-orders.status', $po), ['status' => 'livre'])->assertSessionHas('success');
        $this->assertSame('livre', $po->fresh()->status);
    }

    public function test_commande_au_dela_de_la_demande_refusee(): void
    {
        $sr = SupplyRequest::create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'requested_by' => $this->admin->id, 'status' => 'approuvee', 'priority' => 'normale']);
        $line = $sr->items()->create(['description' => 'Ciment', 'quantity' => 10, 'unit' => 'sac', 'material_id' => $this->ciment->id]);

        $this->post(route('purchase-orders.store'), [
            'project_id' => $this->project->id, 'supplier_id' => $this->supplier->id, 'supply_request_id' => $sr->id,
            'order_date' => now()->toDateString(), 'tva_rate' => 20,
            'items' => [['supply_request_item_id' => $line->id, 'material_id' => $this->ciment->id, 'description' => 'Ciment', 'quantity' => 12, 'unit_price' => 100]],
        ])->assertSessionHasErrors('items.0.quantity');
        $this->assertSame(0, PurchaseOrder::count());
    }

    public function test_bc_annule_rend_la_demande_de_nouveau_commandable(): void
    {
        $sr = SupplyRequest::create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'requested_by' => $this->admin->id, 'status' => 'approuvee', 'priority' => 'normale']);
        $line = $sr->items()->create(['description' => 'Ciment', 'quantity' => 10, 'unit' => 'sac']);

        $this->post(route('purchase-orders.store'), [
            'project_id' => $this->project->id, 'supplier_id' => $this->supplier->id, 'supply_request_id' => $sr->id,
            'order_date' => now()->toDateString(), 'tva_rate' => 20,
            'items' => [['supply_request_item_id' => $line->id, 'description' => 'Ciment', 'quantity' => 10, 'unit_price' => 100]],
        ]);
        $this->assertSame('commandee', $sr->fresh()->status);

        $this->patch(route('purchase-orders.status', PurchaseOrder::first()), ['status' => 'annule'])->assertSessionHas('success');
        $this->assertSame('approuvee', $sr->fresh()->status);
    }

    public function test_permissions_bons_de_commande_cote_serveur(): void
    {
        $comptable = $this->makeUser($this->company, 'comptable');
        $this->actAs($comptable);

        $this->get(route('purchase-orders.index'))->assertForbidden();
        $this->get(route('purchase-orders.create'))->assertForbidden();
        $this->post(route('purchase-orders.store'), [])->assertForbidden();
        $this->get(route('supply-requests.index'))->assertForbidden();
    }

    public function test_validation_reservee_aux_responsables(): void
    {
        $this->actAs($this->admin);
        $po = $this->makePo([['description' => 'Sable', 'quantity' => 5, 'unit_price' => 100]], 'brouillon');

        // Le magasinier voit les BC de son dépôt, peut réceptionner, mais pas valider
        $magasinier = $this->makeUser($this->company, 'magasinier');
        $magasinier->managedWarehouses()->sync([$this->warehouse->id]);
        $this->actAs($magasinier);
        $this->get(route('purchase-orders.show', $po))->assertOk();
        $this->patch(route('purchase-orders.status', $po), ['status' => 'valide'])->assertForbidden();
    }

    public function test_magasinier_ne_voit_pas_les_bc_des_autres_depots(): void
    {
        $other = Warehouse::create(['company_id' => $this->company->id, 'name' => 'Dépôt Sud']);
        $po = $this->makePo([['description' => 'Sable', 'quantity' => 5, 'unit_price' => 100]]);
        $po->update(['warehouse_id' => $other->id]);

        $magasinier = $this->makeUser($this->company, 'magasinier');
        $magasinier->managedWarehouses()->sync([$this->warehouse->id]);
        $this->actAs($magasinier);

        $this->get(route('purchase-orders.index'))->assertOk()->assertDontSee($po->reference);
        $this->get(route('purchase-orders.show', $po))->assertForbidden();
        $this->get(route('purchase-orders.receive', $po))->assertForbidden();
    }

    public function test_fournisseur_d_une_autre_societe_refuse(): void
    {
        $foreign = Supplier::withoutGlobalScopes()->create(['company_id' => $this->makeCompany()->id, 'name' => 'Ailleurs']);

        $this->post(route('purchase-orders.store'), [
            'project_id' => $this->project->id, 'supplier_id' => $foreign->id,
            'order_date' => now()->toDateString(), 'tva_rate' => 20,
            'items' => [['description' => 'X', 'quantity' => 1, 'unit_price' => 1]],
        ])->assertSessionHasErrors('supplier_id');
    }

    public function test_chef_chantier_limite_a_ses_chantiers(): void
    {
        $autre = Project::create(['company_id' => $this->company->id, 'client_id' => $this->makeClient($this->company)->id, 'name' => 'Autre chantier']);
        $chef = $this->makeUser($this->company, 'chef_chantier');
        $chef->managedProjects()->sync([$this->project->id]);

        $foreignSr = SupplyRequest::create(['company_id' => $this->company->id, 'project_id' => $autre->id,
            'requested_by' => $this->admin->id, 'status' => 'soumise', 'priority' => 'normale']);

        $this->actAs($chef);
        $this->post(route('supply-requests.store'), [
            'project_id' => $autre->id, 'priority' => 'normale',
            'items' => [['description' => 'Sable', 'quantity' => 2]],
        ])->assertForbidden();
        $this->get(route('supply-requests.show', $foreignSr))->assertForbidden();
        $this->get(route('supply-requests.index'))->assertOk()->assertDontSee($foreignSr->reference);
    }

    public function test_refus_avec_motif_notifie_le_demandeur(): void
    {
        $chef = $this->makeUser($this->company, 'chef_chantier');
        $chef->managedProjects()->sync([$this->project->id]);
        $sr = SupplyRequest::create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'requested_by' => $chef->id, 'status' => 'soumise', 'priority' => 'normale']);
        $sr->items()->create(['description' => 'Sable', 'quantity' => 2]);

        $this->actAs($this->admin);
        $this->post(route('supply-requests.reject', $sr), [])->assertSessionHasErrors('rejection_reason');
        $this->post(route('supply-requests.reject', $sr), ['rejection_reason' => 'Stock suffisant au dépôt'])->assertSessionHas('success');

        $this->assertSame('refusee', $sr->fresh()->status);
        $this->assertSame(1, $chef->notifications()->count());
        // Une demande refusée ne peut pas être commandée
        $this->get(route('purchase-orders.create', ['supply_request_id' => $sr->id]))->assertRedirect(route('supply-requests.show', $sr));
    }

    public function test_ajustement_negatif_diminue_le_stock(): void
    {
        $base = ['warehouse_id' => $this->warehouse->id, 'material_id' => $this->ciment->id, 'item_name' => 'Ciment',
                 'unit' => 'sac', 'movement_date' => now()->toDateString()];

        $this->post(route('stock-movements.store'), $base + ['type' => 'entree', 'quantity' => 50])->assertRedirect();
        $this->post(route('stock-movements.store'), $base + ['type' => 'ajustement', 'quantity' => 3, 'adjustment_direction' => 'moins'])->assertRedirect();
        $this->post(route('stock-movements.store'), $base + ['type' => 'ajustement', 'quantity' => 1, 'adjustment_direction' => 'plus'])->assertRedirect();

        $this->assertEquals(48, $this->stockOf($this->ciment, $this->warehouse));
        $this->assertEquals(48, (float) $this->ciment->fresh()->stock_quantity);
    }

    public function test_tableau_de_bord_avec_alertes_appro_et_stock(): void
    {
        // Alerte stock bas sur un chantier en cours + demande à approuver + BC en retard
        $this->project->update(['status' => 'en_cours']);
        $this->warehouse->update(['project_id' => $this->project->id]);
        \App\Models\ProjectMaterialThreshold::create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'material_id' => $this->ciment->id, 'min_threshold' => 10]);
        SupplyRequest::create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'requested_by' => $this->admin->id, 'status' => 'soumise', 'priority' => 'normale']);
        $po = $this->makePo([['description' => 'Sable', 'quantity' => 5, 'unit_price' => 100]]);
        $po->update(['delivery_date' => now()->subDays(3)->toDateString()]);

        $this->get(route('dashboard'))->assertOk()
            ->assertSee('alertes stock')
            ->assertSee('à approuver')
            ->assertSee('livraison(s) en retard');

        // Bouton « Demander » sur l'alerte stock de la fiche chantier
        $this->get(route('projects.show', $this->project))->assertOk()
            ->assertSee(route('supply-requests.create', ['project_id' => $this->project->id, 'material_id' => $this->ciment->id, 'quantity' => 10]));
    }
}
