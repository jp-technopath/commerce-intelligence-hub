<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Role extends Model
{
    use HasFactory;

    public const ROLE_SUPER_ADMIN = 'super_admin';
    public const ROLE_CUSTOMER_ADMIN = 'customer_admin';
    public const ROLE_PRODUCT_OWNER = 'product_owner';
    public const ROLE_ANALYST = 'analyst';
    public const ROLE_CLIENT_USER = 'client_user';
    public const ROLE_ENGINEER = 'engineer';
    public const ROLE_OPERATIONS_FINANCE = 'operations_finance';
    public const ROLE_MCP_CONTENT_PROPOSER = 'mcp_content_proposer';
    public const ROLE_MCP_CONTENT_REVIEWER = 'mcp_content_reviewer';
    public const ROLE_MCP_CONTENT_APPROVER = 'mcp_content_approver';
    public const ROLE_MCP_CONTENT_PUBLISHER = 'mcp_content_publisher';

    /**
     * Roles that explicitly designate internal Technopath agency staff (never customer_admin,
     * product_owner, client_user, or additive mcp_* roles on their own).
     *
     * @var list<string>
     */
    public const INTERNAL_STAFF_ROLES = [
        self::ROLE_SUPER_ADMIN,
        'Super Admin',
        self::ROLE_ENGINEER,
        self::ROLE_ANALYST,
        self::ROLE_OPERATIONS_FINANCE,
    ];

    /**
     * Tenant-scoped additive MCP governance roles that may be assigned to external
     * customer users or internal operators without elevating portal visibility.
     *
     * @var list<string>
     */
    public const MCP_ADDITIVE_ROLES = [
        self::ROLE_MCP_CONTENT_PROPOSER,
        self::ROLE_MCP_CONTENT_REVIEWER,
        self::ROLE_MCP_CONTENT_APPROVER,
        self::ROLE_MCP_CONTENT_PUBLISHER,
    ];

    protected $fillable = [
        'name',
        'description',
    ];

    /**
     * Scoped user role assignments.
     */
    public function assignments(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(UserRoleAssignment::class);
    }

    /**
     * The users that belong to the role (legacy table).
     * @deprecated Use userRoleAssignments / activeRoleAssignments instead.
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class);
    }

    /**
     * The permissions that belong to the role.
     */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class);
    }
}
