<?php

declare(strict_types=1);

namespace App\Domains\IdentityAccess\Enums;

enum StaffRole: string
{
    case SupportAgent = 'support_agent';
    case DisputeOfficer = 'dispute_officer';
    case ComplianceOfficer = 'compliance_officer';
    case FinanceOperator = 'finance_operator';
    case RiskOfficer = 'risk_officer';
    case Admin = 'admin';
    case SuperAdmin = 'super_admin';
}
