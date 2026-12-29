<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Illuminate\Database\Seeder;

class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // 1. Define all permissions grouped by family
        $permissionFamilies = [
            'dashboard' => ['view'],
            'clients' => ['view', 'view_any', 'create', 'update', 'delete', 'manage'],
            'projects' => ['view', 'view_any', 'create', 'update', 'delete', 'manage', 'approve'],
            'contacts' => ['view', 'view_any', 'create', 'update', 'delete', 'manage'],
            'integrations' => ['view', 'view_any', 'create', 'update', 'delete', 'manage'],
            'environments' => ['view', 'view_any', 'create', 'update', 'delete', 'manage'],
            'intelligence' => ['view', 'view_any', 'create', 'update', 'delete', 'manage'],
            'findings' => ['view', 'view_any', 'create', 'update', 'delete', 'approve'],
            'knowledge_base' => ['view', 'view_any', 'create', 'update', 'delete'],
            'project_briefs' => ['view', 'view_any', 'create', 'update', 'delete', 'approve'],
            'recommendations' => ['view', 'view_any', 'create', 'update', 'delete', 'approve'],
            'development_requests' => ['view', 'view_any', 'create', 'update', 'delete', 'approve', 'prioritize', 'cancel'],
            'agent_runs' => ['view', 'view_any', 'execute', 'approve'],
            'pull_requests' => ['view', 'view_any', 'create', 'update', 'approve'],
            'approvals' => ['view', 'approve'],
            'testing' => ['view', 'execute', 'approve'],
            'repositories' => ['view', 'view_any', 'manage'],
            'deployments' => ['view', 'view_any', 'create', 'update', 'approve', 'execute'],
            'meetings' => ['view', 'view_any', 'create', 'update', 'delete'],
            'financials' => ['view_customer', 'view_internal', 'manage_budget', 'manage_billing'],
            'users' => ['view', 'view_any', 'create', 'update', 'delete', 'assign_roles'],
            'roles' => ['view', 'view_any', 'create', 'update', 'delete'],
            'platform_settings' => ['view', 'manage'],
            'system_prompts' => ['view', 'view_any', 'update', 'publish', 'rollback'],
            'mcp' => [
                'catalog_read',
                'config_view',
                'config_propose',
                'config_publish',
                'access_manage',
                'content_propose',
                'content_review',
                'content_approve',
                'content_publish',
            ],
        ];

        $createdPermissions = [];

        foreach ($permissionFamilies as $family => $actions) {
            foreach ($actions as $action) {
                $permissionName = "{$family}.{$action}";
                $permission = Permission::firstOrCreate(
                    ['name' => $permissionName],
                    ['description' => "Allows {$action} on {$family}"]
                );
                $createdPermissions[$permissionName] = $permission->id;
            }
        }

        // 2. Define standard roles with descriptions and permissions
        $rolesDefinition = [
            Role::ROLE_SUPER_ADMIN => [
                'label' => 'Super Admin',
                'description' => 'Global system administrator with unrestricted platform access (explicit opt-in required for MCP content writes).',
                'permissions' => array_values(array_diff(array_keys($createdPermissions), [
                    'mcp.content_propose',
                    'mcp.content_approve',
                    'mcp.content_publish',
                ])),
            ],
            Role::ROLE_CUSTOMER_ADMIN => [
                'label' => 'Customer Admin',
                'description' => 'Customer account administrator managing customer projects, users, and requests.',
                'permissions' => [
                    'dashboard.view', 'clients.view', 'clients.view_any', 'projects.view', 'projects.view_any',
                    'projects.approve', 'contacts.view', 'contacts.view_any', 'contacts.create', 'contacts.update',
                    'findings.view', 'findings.view_any', 'knowledge_base.view', 'knowledge_base.view_any',
                    'project_briefs.view', 'project_briefs.view_any', 'recommendations.view', 'recommendations.view_any',
                    'development_requests.view', 'development_requests.view_any', 'development_requests.create',
                    'development_requests.prioritize', 'development_requests.cancel', 'testing.view', 'testing.approve', 'meetings.view',
                    'meetings.view_any', 'financials.view_customer', 'users.view', 'users.view_any',
                    'users.create', 'users.update', 'users.assign_roles',
                    'mcp.catalog_read', 'mcp.config_view', 'mcp.config_propose',
                ],
            ],
            Role::ROLE_PRODUCT_OWNER => [
                'label' => 'Product Owner',
                'description' => 'Owns business scope, feature definitions, and business outcomes.',
                'permissions' => [
                    'dashboard.view', 'clients.view', 'clients.view_any', 'projects.view', 'projects.view_any',
                    'projects.create', 'projects.update', 'projects.approve', 'intelligence.view', 'intelligence.view_any',
                    'findings.view', 'findings.view_any', 'findings.create', 'findings.update', 'findings.approve',
                    'knowledge_base.view', 'knowledge_base.view_any', 'knowledge_base.create', 'knowledge_base.update',
                    'project_briefs.view', 'project_briefs.view_any', 'project_briefs.create', 'project_briefs.update',
                    'project_briefs.approve', 'recommendations.view', 'recommendations.view_any', 'recommendations.create',
                    'recommendations.update', 'recommendations.approve', 'development_requests.view',
                    'development_requests.view_any', 'development_requests.create', 'development_requests.update',
                    'development_requests.approve', 'development_requests.prioritize', 'development_requests.cancel', 'agent_runs.view',
                    'agent_runs.view_any', 'agent_runs.approve', 'testing.view', 'testing.approve',
                    'deployments.view', 'deployments.view_any', 'meetings.view', 'meetings.view_any',
                    'meetings.create', 'meetings.update', 'financials.view_customer',
                    'system_prompts.view', 'system_prompts.view_any', 'system_prompts.update', 'system_prompts.publish', 'system_prompts.rollback',
                    'mcp.catalog_read', 'mcp.config_view', 'mcp.config_propose', 'mcp.config_publish',
                ],
            ],
            Role::ROLE_ANALYST => [
                'label' => 'Analyst',
                'description' => 'Analyzes performance data, generates findings, and drafts recommendations.',
                'permissions' => [
                    'dashboard.view', 'clients.view', 'clients.view_any', 'projects.view', 'projects.view_any',
                    'intelligence.view', 'intelligence.view_any', 'intelligence.create', 'intelligence.update',
                    'findings.view', 'findings.view_any', 'findings.create', 'findings.update',
                    'knowledge_base.view', 'knowledge_base.view_any', 'knowledge_base.create', 'knowledge_base.update',
                    'project_briefs.view', 'project_briefs.view_any', 'project_briefs.create', 'project_briefs.update',
                    'recommendations.view', 'recommendations.view_any', 'recommendations.create', 'recommendations.update',
                    'development_requests.view', 'development_requests.view_any', 'development_requests.create',
                    'meetings.view', 'meetings.view_any', 'meetings.create', 'meetings.update',
                    'deployments.view', 'deployments.view_any', 'financials.view_customer',
                    'mcp.catalog_read', 'mcp.config_view', 'mcp.config_propose',
                ],
            ],
            Role::ROLE_CLIENT_USER => [
                'label' => 'Client',
                'description' => 'Customer-facing client portal user with access to customer-approved project status, findings, and recommendations.',
                'permissions' => [
                    'dashboard.view', 'projects.view', 'findings.view', 'recommendations.view',
                    'project_briefs.view', 'knowledge_base.view', 'financials.view_customer',
                ],
            ],
            Role::ROLE_ENGINEER => [
                'label' => 'Engineer',
                'description' => 'Technical developer working on code, agent runs, pull requests, and deployments.',
                'permissions' => [
                    'dashboard.view', 'projects.view', 'projects.view_any', 'environments.view', 'environments.view_any',
                    'intelligence.view', 'intelligence.view_any', 'project_briefs.view', 'project_briefs.view_any',
                    'development_requests.view', 'development_requests.view_any', 'development_requests.update',
                    'development_requests.cancel', 'agent_runs.view', 'agent_runs.view_any', 'agent_runs.execute', 'pull_requests.view',
                    'pull_requests.view_any', 'pull_requests.create', 'pull_requests.update', 'pull_requests.approve',
                    'testing.view', 'testing.execute', 'repositories.view', 'repositories.view_any', 'repositories.manage',
                    'deployments.view', 'deployments.view_any', 'deployments.create', 'deployments.update', 'deployments.approve',
                    'meetings.view', 'meetings.view_any',
                    'mcp.catalog_read', 'mcp.config_view',
                ],
            ],
            Role::ROLE_OPERATIONS_FINANCE => [
                'label' => 'Operations & Finance',
                'description' => 'Internal agency operations, finance, budgeting, billing review, meetings, and executive reporting without engineering, integration-credential, or MCP write access.',
                'permissions' => [
                    'dashboard.view', 'clients.view', 'clients.view_any', 'projects.view', 'projects.view_any',
                    'findings.view', 'findings.view_any', 'recommendations.view', 'recommendations.view_any',
                    'meetings.view', 'meetings.view_any', 'meetings.create', 'meetings.update',
                    'financials.view_customer', 'financials.view_internal', 'financials.manage_budget', 'financials.manage_billing',
                ],
            ],
            Role::ROLE_MCP_CONTENT_PROPOSER => [
                'label' => 'MCP Content Proposer',
                'description' => 'Opt-in customer or operator role allowed to propose AI-assisted Magento product content updates.',
                'permissions' => ['mcp.catalog_read', 'mcp.config_view', 'mcp.content_propose', 'mcp.content_review'],
            ],
            Role::ROLE_MCP_CONTENT_REVIEWER => [
                'label' => 'MCP Content Reviewer',
                'description' => 'Opt-in role allowed to view pending and historical product content proposals in Forge.',
                'permissions' => ['mcp.content_review'],
            ],
            Role::ROLE_MCP_CONTENT_APPROVER => [
                'label' => 'MCP Content Approver',
                'description' => 'Opt-in role allowed to approve or reject proposed product content updates.',
                'permissions' => ['mcp.content_review', 'mcp.content_approve'],
            ],
            Role::ROLE_MCP_CONTENT_PUBLISHER => [
                'label' => 'MCP Content Publisher',
                'description' => 'Opt-in role allowed to execute approved Magento product content updates and rollbacks.',
                'permissions' => ['mcp.content_review', 'mcp.content_publish'],
            ],
        ];

        foreach ($rolesDefinition as $machineName => $info) {
            // Check if role exists under machine name or display label (e.g., 'Super Admin')
            $role = Role::where('name', $machineName)
                ->orWhere('name', $info['label'])
                ->first();

            if (! $role) {
                $role = Role::create([
                    'name'        => $machineName,
                    'description' => $info['description'],
                ]);
            } else {
                // Ensure machine name is updated
                $role->update([
                    'name'        => $machineName,
                    'description' => $info['description'],
                ]);
            }

            // Sync permissions
            $permissionIds = array_filter(array_map(
                fn ($permName) => $createdPermissions[$permName] ?? null,
                $info['permissions']
            ));

            $role->permissions()->sync($permissionIds);
        }

        // 3. Map existing users with is_admin = true to super_admin UserRoleAssignment
        $superAdminRole = Role::where('name', Role::ROLE_SUPER_ADMIN)->first();

        if ($superAdminRole) {
            $adminUsers = User::where('is_admin', true)->get();
            foreach ($adminUsers as $user) {
                UserRoleAssignment::firstOrCreate(
                    [
                        'user_id' => $user->id,
                        'role_id' => $superAdminRole->id,
                    ],
                    [
                        'is_active' => true,
                        'notes'     => 'Automatically migrated from legacy is_admin flag.',
                    ]
                );
            }
        }
    }
}
