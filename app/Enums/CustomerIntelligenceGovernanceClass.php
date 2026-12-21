<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Strict 4-class governance taxonomy for Forge's platform-independent
 * Shared Customer Intelligence Architecture.
 *
 * Advisory knowledge and external catalog payloads must NEVER elevate to
 * authorization or override deterministic rules or server-side policies.
 */
enum CustomerIntelligenceGovernanceClass: string
{
    case AdvisoryBusinessKnowledge = 'advisory_business_knowledge';
    case MandatoryBusinessRules = 'mandatory_business_rules';
    case SecurityPoliciesAndPermissions = 'security_policies_and_permissions';
    case VerifiedBusinessPerformanceData = 'verified_business_performance_data';
}
