import crypto from 'crypto';
import { execute, queryOne, query } from './db';

/**
 * Create a test user directly in the database.
 * Returns the user ID.
 */
export async function createTestUser(
  overrides: {
    email?: string;
    name?: string;
    password?: string;
    status?: string;
    role?: string;
    language?: string;
    user_group_id?: number;
  } = {}
): Promise<{ id: number; uuid: string; email: string; password: string }> {
  const uid = crypto.randomBytes(4).toString('hex');
  const email = overrides.email || `e2e-user-${uid}@e2e-test.local`;
  const name = overrides.name || `E2E User ${uid}`;
  const rawPassword = overrides.password || 'E2eTestPass123!';

  // Use PHP's password_hash format for Argon2id - we'll generate a bcrypt hash
  // that Symfony can verify. Actually, we need to use the Docker PHP container.
  // Simpler approach: use a pre-hashed password for the known test password.
  const passwordHash = await hashPassword(rawPassword);

  const userGroupId = overrides.user_group_id || await getDefaultUserGroupId();

  const uuid = crypto.randomUUID();

  const result = await execute(
    `INSERT INTO users (uuid, email, name, password, status, role, language, timezone, country, user_group_id, email_verified_at, created_at, updated_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, 'UTC', 'US', ?, NOW(), NOW(), NOW())`,
    [
      uuid,
      email,
      name,
      passwordHash,
      overrides.status || 'active',
      overrides.role || 'user',
      overrides.language || 'en',
      userGroupId,
    ]
  );

  return { id: result.insertId, uuid, email, password: rawPassword };
}

/**
 * Hash password using PHP's password_hash via Docker.
 */
async function hashPassword(password: string): Promise<string> {
  const { execSync } = await import('child_process');
  const escaped = password.replace(/'/g, "'\\''");
  const result = execSync(
    `docker exec nimisto_php php -r "echo password_hash('${escaped}', PASSWORD_ARGON2ID);"`,
    { encoding: 'utf8' }
  );
  return result.trim();
}

async function getDefaultUserGroupId(): Promise<number> {
  const group = await queryOne<any>(`SELECT id FROM user_groups WHERE is_default = 1 LIMIT 1`);
  return group?.id || 4;
}

/**
 * Create a test zone in the database.
 * Note: This does NOT create the zone in PowerDNS. Use the UI or API for that.
 */
export async function createTestZoneDirect(
  userId: number,
  domain?: string
): Promise<{ domain: string }> {
  const uid = crypto.randomBytes(4).toString('hex');
  const zoneDomain = domain || `e2e-${uid}.test`;

  const nsGroup = await queryOne<any>(`SELECT id FROM ns_groups LIMIT 1`);

  await execute(
    `INSERT INTO user_domains (user_id, domain_name, ns_group_id, status, created_at, updated_at)
     VALUES (?, ?, ?, 'active', NOW(), NOW())`,
    [userId, zoneDomain, nsGroup?.id || 4]
  );

  return { domain: zoneDomain };
}
