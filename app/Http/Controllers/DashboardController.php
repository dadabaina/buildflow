<?php

namespace App\Http\Controllers;

use App\Models\Client;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Project;
use Illuminate\Support\Facades\DB;

use App\Services\FinancialAnalyticsService;

class DashboardController extends Controller
{
    protected $analytics;

    public function __construct(FinancialAnalyticsService $analytics)
    {
        $this->analytics = $analytics;
    }

    public function index()
    {
        if (auth()->user()->hasRole('chef_chantier')) {
            return $this->chefChantierDashboard();
        }

        // Ce tableau de bord est financier : sans la permission prices.view (ex. magasinier),
        // on renvoie vers une page sans montants.
        if (! auth()->user()->can('prices.view')) {
            if (auth()->user()->can('stock.view')) {
                return redirect()->route('stock.dashboard');
            }
            if (auth()->user()->can('supply_requests.view')) {
                return redirect()->route('supply-requests.index');
            }
            abort(403);
        }

        $company = auth()->user()->company;

        // Projets par statut
        $projectStats = $company->projects()->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        // KPIs financiers du mois en cours
        $month = now()->month;
        $year  = now()->year;

        $monthlyExpenses = $company->expenses()->where('status', 'validee')
            ->whereMonth('expense_date', $month)
            ->whereYear('expense_date', $year)
            ->sum('total_amount');

        $monthlyPayments = $company->payments()
            ->whereMonth('payment_date', $month)
            ->whereYear('payment_date', $year)
            ->sum('amount');

        // Nouveaux KPIs Proactifs via Service
        $cashFlow = $this->analytics->getCashFlowForecast($company);
        
        // Santé des chantiers actifs
        $activeProjectsHealth = $company->projects()
            ->where('status', 'en_cours')
            ->get()
            ->map(function($project) {
                return array_merge(
                    ['id' => $project->id, 'name' => $project->name, 'reference' => $project->reference],
                    $this->analytics->getProjectHealth($project)
                );
            });

        // Factures en retard
        $overdueInvoices = $company->invoices()
            ->whereNotIn('status', ['soldee', 'annulee', 'brouillon'])
            ->where('due_date', '<', now());
        
        $overdueInvoicesCount = $overdueInvoices->count();
        $totalOverdueAmount = $overdueInvoices->sum('amount_remaining');

        // Devis en attente
        $pendingQuotesCount = $company->quotes()->where('status', 'envoye')->count();

        // Alertes Stocks (utilisant la méthode existante du modèle Project)
        $allStockAlerts = collect();
        foreach ($company->projects()->where('status', 'en_cours')->get() as $project) {
            $allStockAlerts = $allStockAlerts->merge($project->getLowStockMaterials());
        }

        // Approvisionnement : demandes à approuver, BC en attente de livraison / en retard
        $procurement = [
            'toApprove'       => auth()->user()->can('supply_requests.approve')
                ? \App\Models\SupplyRequest::where('status', 'soumise')->count() : 0,
            'awaitingDelivery' => \App\Models\PurchaseOrder::whereIn('status', ['valide', 'partiellement_livre'])->count(),
            'lateDelivery'     => \App\Models\PurchaseOrder::whereIn('status', ['valide', 'partiellement_livre'])
                ->whereNotNull('delivery_date')->whereDate('delivery_date', '<', today())->count(),
        ];

        // 5 projets récents
        $recentProjects = $company->projects()->with('client')
            ->latest()
            ->take(5)
            ->get();

        // 5 dépenses en attente de validation
        $pendingExpenses = $company->expenses()->with(['project', 'category'])
            ->where('status', 'saisie')
            ->latest()
            ->take(5)
            ->get();

        // Totaux globaux
        $totalClients  = $company->clients()->count();
        $totalProjects = $company->projects()->count();
        $activeProjectsCount = $activeProjectsHealth->count();

        return view('dashboard', compact(
            'projectStats',
            'monthlyExpenses',
            'monthlyPayments',
            'overdueInvoicesCount',
            'totalOverdueAmount',
            'pendingQuotesCount',
            'recentProjects',
            'pendingExpenses',
            'totalClients',
            'totalProjects',
            'activeProjectsCount',
            'cashFlow',
            'activeProjectsHealth',
            'allStockAlerts',
            'procurement'
        ));
    }

    private function chefChantierDashboard()
    {
        $projects = auth()->user()->managedProjects()->with('client')->orderBy('name')->get();

        $projectsHealth = $projects->map(function ($project) {
            $health = $project->status === 'en_cours'
                ? $this->analytics->getProjectHealth($project)
                : ['progress_percent' => null, 'budget_consumption_percent' => null, 'drift_alert' => false];

            return array_merge([
                'id'                 => $project->id,
                'name'               => $project->name,
                'reference'          => $project->reference,
                'client'             => $project->client,
                'status_libelle'     => $project->status_libelle,
                'status_badge_class' => $project->status_badge_class,
            ], $health);
        });

        $activeProjectsCount = $projects->where('status', 'en_cours')->count();

        return view('dashboard-chef-chantier', compact('projectsHealth', 'activeProjectsCount'));
    }
}
