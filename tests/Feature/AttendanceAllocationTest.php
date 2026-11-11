<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\Company;
use App\Models\Employee;
use App\Models\JobType;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;

/**
 * Répartition d'une journée de pointage entre plusieurs tâches et postes,
 * délai de 48 h pour le chef de chantier, et coût de main-d'œuvre par tâche.
 */
class AttendanceAllocationTest extends RecetteTestCase
{
    private Company $company;
    private User $admin;
    private User $chef;
    private Project $project;
    private Employee $jean;
    private JobType $macon;
    private JobType $coffreur;
    private Task $coffrage;
    private Task $murs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = $this->makeCompany();
        $this->admin   = $this->actingAsCompanyUser($this->company, 'admin');
        $this->project = Project::create(['company_id' => $this->company->id, 'client_id' => $this->makeClient($this->company)->id, 'name' => 'Villa Ivandry']);

        $this->macon    = JobType::create(['company_id' => $this->company->id, 'name' => 'Maçon']);
        $this->coffreur = JobType::create(['company_id' => $this->company->id, 'name' => 'Coffreur']);

        // 40 000 Ar / jour = 5 000 Ar / h
        $this->jean = Employee::create(['company_id' => $this->company->id, 'first_name' => 'Jean', 'last_name' => 'Rakoto',
            'payment_frequency' => 'journalier', 'daily_rate' => 40000]);
        $this->jean->jobTypes()->attach([$this->macon->id, $this->coffreur->id]);
        $this->project->employees()->attach($this->jean->id, ['is_active' => true]);

        $this->coffrage = Task::create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'created_by' => $this->admin->id, 'title' => 'Coffrage dalle R+1']);
        $this->murs = Task::create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'created_by' => $this->admin->id, 'title' => 'Élévation murs']);
        $this->coffrage->employees()->attach($this->jean->id);
        $this->murs->employees()->attach($this->jean->id);

        $this->chef = $this->makeUser($this->company, 'chef_chantier');
        $this->chef->managedProjects()->sync([$this->project->id]);
    }

    private function actAs(User $user): void
    {
        $this->actingAs($user);
        session(['company_id' => $this->company->id]);
        setPermissionsTeamId($this->company->id);
    }

    private function day(?string $date = null, string $status = 'present', ?float $hours = 8): Attendance
    {
        return Attendance::create([
            'company_id' => $this->company->id, 'project_id' => $this->project->id, 'employee_id' => $this->jean->id,
            'work_date' => $date ?? today()->toDateString(), 'check_in' => '07:00', 'check_out' => '16:00',
            'break_hours' => 1, 'hours_worked' => $hours, 'days_worked' => $hours ? $hours / 8 : null,
            'status' => $status, 'created_by' => $this->admin->id,
        ]);
    }

    public function test_chef_repartit_la_journee_sur_deux_taches_et_deux_postes(): void
    {
        $att = $this->day();
        $this->actAs($this->chef);

        $this->get(route('attendances.allocations.edit', $att))->assertOk()->assertSee('Coffrage dalle R+1');
        $this->put(route('attendances.allocations.update', $att), ['lines' => [
            ['task_id' => $this->coffrage->id, 'job_type_id' => $this->coffreur->id, 'hours' => 3],
            ['task_id' => $this->murs->id, 'job_type_id' => $this->macon->id, 'hours' => 5],
        ]])->assertRedirect(route('attendances.allocations.edit', $att))->assertSessionHas('success')->assertSessionMissing('warning');

        $att->refresh();
        $this->assertCount(2, $att->allocations);
        $this->assertEquals(0, $att->unallocatedHours());
        $this->assertSame($this->murs->id, $att->task_id, 'Tâche principale = celle qui a le plus d\'heures');
        $this->assertSame($this->chef->id, $att->allocations->first()->updated_by);
    }

    public function test_heures_non_reparties_donnent_un_avertissement(): void
    {
        $att = $this->day();
        $this->actAs($this->chef);

        $this->put(route('attendances.allocations.update', $att), ['lines' => [
            ['task_id' => $this->coffrage->id, 'job_type_id' => $this->coffreur->id, 'hours' => 6],
        ]])->assertSessionHas('warning', fn ($w) => str_contains($w, '2 h'));

        $this->assertEquals(2, $att->fresh()->unallocatedHours());
    }

    public function test_total_superieur_aux_heures_de_presence_refuse(): void
    {
        $att = $this->day();
        $this->actAs($this->chef);

        $this->put(route('attendances.allocations.update', $att), ['lines' => [
            ['task_id' => $this->coffrage->id, 'hours' => 5],
            ['task_id' => $this->murs->id, 'hours' => 4],
        ]])->assertSessionHasErrors('lines');

        $this->assertCount(0, $att->allocations()->get());
    }

    public function test_poste_hors_des_postes_de_l_employe_refuse(): void
    {
        $electricien = JobType::create(['company_id' => $this->company->id, 'name' => 'Électricien']);
        $att = $this->day();
        $this->actAs($this->chef);

        $this->put(route('attendances.allocations.update', $att), ['lines' => [
            ['task_id' => $this->coffrage->id, 'job_type_id' => $electricien->id, 'hours' => 8],
        ]])->assertSessionHasErrors('lines.0.job_type_id');
    }

    public function test_tache_non_affectee_acceptee_avec_avertissement(): void
    {
        $autre = Task::create(['company_id' => $this->company->id, 'project_id' => $this->project->id,
            'created_by' => $this->admin->id, 'title' => 'Ferraillage poteaux']);
        $att = $this->day();
        $this->actAs($this->chef);

        $this->put(route('attendances.allocations.update', $att), ['lines' => [
            ['task_id' => $autre->id, 'job_type_id' => $this->macon->id, 'hours' => 8],
        ]])->assertSessionHas('warning', fn ($w) => str_contains($w, 'Ferraillage poteaux'));

        $this->assertCount(1, $att->allocations()->get());
    }

    public function test_tache_d_un_autre_chantier_refusee(): void
    {
        $autreChantier = Project::create(['company_id' => $this->company->id, 'client_id' => $this->makeClient($this->company)->id, 'name' => 'Autre']);
        $tache = Task::create(['company_id' => $this->company->id, 'project_id' => $autreChantier->id,
            'created_by' => $this->admin->id, 'title' => 'Ailleurs']);
        $att = $this->day();
        $this->actAs($this->chef);

        $this->put(route('attendances.allocations.update', $att), ['lines' => [['task_id' => $tache->id, 'hours' => 8]]])
            ->assertSessionHasErrors('lines.0.task_id');
    }

    public function test_delai_de_48h_pour_le_chef_puis_correction_par_un_responsable(): void
    {
        $avantHier = $this->day(today()->subDays(2)->toDateString());
        $troisJours = $this->day(today()->subDays(3)->toDateString());

        $this->actAs($this->chef);
        $this->get(route('attendances.allocations.edit', $avantHier))->assertOk();
        $this->get(route('attendances.allocations.edit', $troisJours))->assertForbidden();

        // L'admin (attendances.edit) peut encore corriger
        $this->actAs($this->admin);
        $this->get(route('attendances.allocations.edit', $troisJours))->assertOk();
    }

    public function test_journee_d_absence_non_repartissable(): void
    {
        $att = $this->day(null, 'absent_justifie', null);
        $this->actAs($this->chef);

        $this->get(route('attendances.allocations.edit', $att))->assertForbidden();
    }

    public function test_chef_d_un_autre_chantier_refuse(): void
    {
        $att = $this->day();
        $autreChef = $this->makeUser($this->company, 'chef_chantier');
        $this->actAs($autreChef);

        $this->get(route('attendances.allocations.edit', $att))->assertForbidden();
    }

    public function test_saisie_avec_une_tache_cree_le_detail_de_la_journee(): void
    {
        $this->post(route('attendances.store'), [
            'project_id' => $this->project->id, 'employee_id' => $this->jean->id, 'task_id' => $this->coffrage->id,
            'work_date' => today()->toDateString(), 'check_in' => '07:00', 'check_out' => '16:00', 'break_hours' => 1,
            'status' => 'present',
        ])->assertRedirect(route('attendances.index'));

        $att = Attendance::where('employee_id', $this->jean->id)->first();
        $this->assertCount(1, $att->allocations);
        $this->assertEquals(8, (float) $att->allocations->first()->hours);
        $this->assertNull($att->allocations->first()->job_type_id, 'Deux postes : pas de poste imposé par défaut');
        $this->get(route('attendances.index'))->assertOk()->assertSee('Coffrage dalle R+1');
    }

    public function test_cout_de_main_d_oeuvre_par_tache(): void
    {
        $att = $this->day();
        $this->put(route('attendances.allocations.update', $att), ['lines' => [
            ['task_id' => $this->coffrage->id, 'job_type_id' => $this->coffreur->id, 'hours' => 3],
            ['task_id' => $this->murs->id, 'job_type_id' => $this->macon->id, 'hours' => 5],
        ]]);

        // 3 h × 5 000 Ar = 15 000 ; 5 h × 5 000 Ar = 25 000
        $byTask = \App\Services\LabourCost::byTask([$this->coffrage->id, $this->murs->id]);
        $this->assertEquals(15000, $byTask[$this->coffrage->id]['cost']);
        $this->assertEquals(25000, $byTask[$this->murs->id]['cost']);

        $this->get(route('tasks.show', $this->coffrage))->assertOk()
            ->assertSee("Main-d'œuvre pointée", false)->assertSee('15 000 MGA')->assertSee('Coffreur');
        $this->get(route('projects.show', $this->project))->assertOk()->assertSee('25 000 MGA');
    }
}
