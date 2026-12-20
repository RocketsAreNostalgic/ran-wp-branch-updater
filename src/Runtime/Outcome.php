<?php

declare(strict_types=1);

namespace RAN\WPBranchUpdater\V1\Runtime;

/** Closed runner-owned terminal outcomes for one synchronous branch deployment. */
enum Outcome: string {
	case DEPLOYED                      = 'deployed';
	case DOWNGRADE_BLOCKED             = 'downgrade_blocked';
	case POLICY_BLOCKED                = 'policy_blocked';
	case ARCHIVE_DOWNLOAD_FAILED       = 'archive_download_failed';
	case PREFLIGHT_FAILED              = 'preflight_failed';
	case PROVIDER_FAILED               = 'provider_failed';
	case LOCK_UNAVAILABLE              = 'lock_unavailable';
	case ARCHIVE_INTEGRITY_FAILED      = 'archive_integrity_failed';
	case DEPLOYMENT_MAINTENANCE_ACTIVE = 'deployment_maintenance_active';
	case UPGRADER_FAILED               = 'upgrader_failed';
	case INTERRUPTED                   = 'interrupted';
	case RESTORATION_UNCERTAIN         = 'restoration_uncertain';
	case MAINTENANCE_REMAINING         = 'maintenance_remaining';
	case INSTALLED_VERSION_MISMATCH    = 'installed_version_mismatch';
	case ACTIVATION_STATE_CHANGED      = 'activation_state_changed';
	case PERSISTENCE_UNCERTAIN         = 'persistence_uncertain';
}
