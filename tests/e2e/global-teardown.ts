import { type FullConfig } from '@playwright/test';
import { cleanupTestData, closePool, execute, query } from './helpers/db';
import { cleanupTestZones } from './helpers/powerdns';

// Store removed NS server associations so we can restore them
let removedAssociations: Array<{ ns_group_id: number; ns_server_id: number }> = [];

export function setRemovedAssociations(associations: typeof removedAssociations) {
  removedAssociations = associations;
}

async function globalTeardown(config: FullConfig) {
  console.log('[E2E Teardown] Cleaning up test data...');

  try {
    await cleanupTestData();
    await cleanupTestZones();

    // Restore NS server group associations that were removed during setup
    if (removedAssociations.length > 0) {
      console.log('[E2E Teardown] Restoring NS server associations...');
      for (const assoc of removedAssociations) {
        await execute(
          'INSERT IGNORE INTO ns_group_servers (ns_group_id, ns_server_id) VALUES (?, ?)',
          [assoc.ns_group_id, assoc.ns_server_id]
        ).catch(() => {});
      }
    }

    const registration = process.env.E2E_REGISTRATION_BEFORE;
    if (registration === '') {
      await execute("DELETE FROM settings WHERE `key` = 'registration.enabled'");
    } else if (registration !== undefined) {
      await execute("UPDATE settings SET value = ? WHERE `key` = 'registration.enabled'", [registration]);
    }

    console.log('[E2E Teardown] Cleanup complete.');
  } catch (error) {
    console.error('[E2E Teardown] Cleanup error:', error);
  } finally {
    await closePool();
  }
}

export default globalTeardown;
