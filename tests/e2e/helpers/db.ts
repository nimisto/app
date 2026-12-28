import mysql from 'mysql2/promise';
import { execSync } from 'child_process';

let pool: mysql.Pool | null = null;

export function getPool(): mysql.Pool {
  if (!pool) {
    pool = mysql.createPool({
      host: '127.0.0.1',
      port: 3311,
      user: 'root',
      password: 'root',
      database: 'nimisto_panel',
      waitForConnections: true,
      connectionLimit: 5,
      charset: 'utf8mb4',
    });
  }
  return pool;
}

export async function query<T = any>(sql: string, params?: any[]): Promise<T[]> {
  const [rows] = await getPool().execute(sql, params);
  return rows as T[];
}

export async function queryOne<T = any>(sql: string, params?: any[]): Promise<T | null> {
  const rows = await query<T>(sql, params);
  return rows[0] ?? null;
}

export async function execute(sql: string, params?: any[]): Promise<mysql.ResultSetHeader> {
  const [result] = await getPool().execute(sql, params);
  return result as mysql.ResultSetHeader;
}

// --- User helpers ---

export async function getUserByEmail(email: string) {
  return queryOne('SELECT * FROM users WHERE email = ?', [email]);
}

export async function getUserById(id: number) {
  return queryOne('SELECT * FROM users WHERE id = ?', [id]);
}

export async function updateUser(id: number, fields: Record<string, any>) {
  const keys = Object.keys(fields);
  const sets = keys.map(k => `${k} = ?`).join(', ');
  const values = keys.map(k => fields[k]);
  await execute(`UPDATE users SET ${sets} WHERE id = ?`, [...values, id]);
}

export async function activateUser(email: string) {
  await execute(
    `UPDATE users SET status = 'active', email_verified_at = NOW(), email_verification_token = NULL WHERE email = ?`,
    [email]
  );
}

// --- Date shifting for lifecycle tests ---

export async function shiftDates(
  table: string,
  id: number,
  fields: string[],
  daysDelta: number
) {
  const sets = fields.map(f => `${f} = DATE_ADD(${f}, INTERVAL ? DAY)`).join(', ');
  const params = fields.map(() => daysDelta);
  await execute(`UPDATE ${table} SET ${sets} WHERE id = ?`, [...params, id]);
}

// --- Cleanup ---

export async function cleanupTestData() {
  const p = getPool();

  // Delete in correct FK order
  await p.execute(`DELETE FROM api_request_logs WHERE user_id IN (SELECT id FROM users WHERE email LIKE '%@e2e-test.local')`);
  await p.execute(`DELETE FROM user_domains WHERE user_id IN (SELECT id FROM users WHERE email LIKE '%@e2e-test.local')`);
  await p.execute(`DELETE FROM user_ns_aliases WHERE user_id IN (SELECT id FROM users WHERE email LIKE '%@e2e-test.local')`);
  await p.execute(`DELETE FROM api_keys WHERE user_id IN (SELECT id FROM users WHERE email LIKE '%@e2e-test.local')`);
  await p.execute(`DELETE FROM two_factor_recovery_codes WHERE user_id IN (SELECT id FROM users WHERE email LIKE '%@e2e-test.local')`);
  await p.execute(`DELETE FROM notifications WHERE user_id IN (SELECT id FROM users WHERE email LIKE '%@e2e-test.local')`);
  await p.execute(`DELETE FROM login_attempts WHERE email LIKE '%@e2e-test.local'`);
  await p.execute(`DELETE FROM password_resets WHERE email LIKE '%@e2e-test.local'`);
  // Sessions table uses PdoSessionHandler format (no user_id column) – skip
  await p.execute(`DELETE FROM audit_log WHERE user_id IN (SELECT id FROM users WHERE email LIKE '%@e2e-test.local')`);
  await p.execute(`DELETE FROM users WHERE email LIKE '%@e2e-test.local'`);

  // Clean up test zones from user_domains
  await p.execute(`DELETE FROM user_domains WHERE domain_name LIKE 'e2e-%.test'`);

  // Clean up test blacklist entries
  await p.execute(`DELETE FROM dns_blacklist WHERE domain_pattern LIKE 'e2e-%.test'`);
}

/**
 * Clear the Symfony rate limiter cache.
 * Call this before tests that trigger rate-limited actions.
 */
export function clearRateLimit() {
  try {
    // Clear rate limiter pool only – clearing cache.app breaks session/security state
    execSync('docker exec nimisto_php php bin/console cache:pool:clear cache.rate_limiter --no-ansi 2>/dev/null', { timeout: 10_000 });
  } catch {}
}

export async function closePool() {
  if (pool) {
    await pool.end();
    pool = null;
  }
}
