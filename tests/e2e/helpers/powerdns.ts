import { execFileSync } from 'child_process';

// The PowerDNS HTTP API is internal to the Docker network (not published to the host),
// so we reach it through the php container: `docker exec nimisto_php curl http://powerdns:8081`.
// The API key is read from the container's own PDNS_API_KEY env, so it stays in sync with
// the stack and is never hard-coded here.
const PHP_CONTAINER = 'nimisto_php';
const PDNS_BASE = 'http://powerdns:8081';

let apiKey: string | null = null;
function getApiKey(): string {
  if (apiKey === null) {
    apiKey = execFileSync('docker', ['exec', PHP_CONTAINER, 'printenv', 'PDNS_API_KEY'], {
      encoding: 'utf8',
    }).trim();
  }
  return apiKey;
}

function pdnsRequest(method: string, path: string, body?: any): any {
  const args = [
    'exec', PHP_CONTAINER,
    'curl', '-sS', '-f', '-X', method,
    '-H', `X-API-Key: ${getApiKey()}`,
    '-H', 'Content-Type: application/json',
    `${PDNS_BASE}${path}`,
  ];
  if (body !== undefined) {
    args.push('--data', JSON.stringify(body));
  }

  let out: string;
  try {
    // args array => no shell, so zone names in the path/body need no escaping.
    // `-f` makes curl exit non-zero on HTTP >= 400, which surfaces here as a throw.
    out = execFileSync('docker', args, { encoding: 'utf8' });
  } catch (e: any) {
    throw new Error(`PowerDNS API ${method} ${path}: ${e.message}`);
  }

  const text = out.trim();
  if (!text) return null; // 204 No Content (e.g. DELETE)
  try {
    return JSON.parse(text);
  } catch {
    return text;
  }
}

/**
 * What the name server answers on port 53, one record per line as `sdig` prints them.
 */
export function digServer(name: string, type: string, dnssec = false): string {
  const args = ['exec', 'nimisto_powerdns', 'sdig', '127.0.0.1', '53', name, type];
  if (dnssec) args.push('dnssec', 'tcp');
  return execFileSync('docker', args, { encoding: 'utf8' });
}

/**
 * Whether the PowerDNS API is reachable (used by global setup for a health log).
 */
export async function serversReachable(): Promise<boolean> {
  try {
    pdnsRequest('GET', '/api/v1/servers');
    return true;
  } catch {
    return false;
  }
}

/**
 * Check if a zone exists in PowerDNS.
 */
export async function zoneExists(domain: string): Promise<boolean> {
  try {
    pdnsRequest('GET', `/api/v1/servers/localhost/zones/${domain}.`);
    return true;
  } catch {
    return false;
  }
}

/**
 * Get a zone from PowerDNS.
 */
export async function getZone(domain: string): Promise<any> {
  return pdnsRequest('GET', `/api/v1/servers/localhost/zones/${domain}.`);
}

/**
 * Get records for a zone from PowerDNS.
 */
export async function getRecords(domain: string): Promise<any[]> {
  const zone = await getZone(domain);
  return zone?.rrsets || [];
}

/**
 * Check if a specific record exists in PowerDNS.
 */
export async function recordExists(
  domain: string,
  name: string,
  type: string,
  content?: string
): Promise<boolean> {
  try {
    const records = await getRecords(domain);
    const fullName = name.endsWith('.') ? name : `${name}.`;
    return records.some(
      (rr: any) =>
        rr.name === fullName &&
        rr.type === type &&
        (content === undefined || rr.records.some((r: any) => r.content === content))
    );
  } catch {
    return false;
  }
}

/**
 * Delete a zone from PowerDNS directly (for cleanup).
 */
export async function deleteZone(domain: string): Promise<void> {
  try {
    pdnsRequest('DELETE', `/api/v1/servers/localhost/zones/${domain}.`);
  } catch {
    // Zone may not exist, ignore errors
  }
}

/**
 * Cleanup all test zones from PowerDNS.
 */
export async function cleanupTestZones(): Promise<void> {
  try {
    const zones = pdnsRequest('GET', '/api/v1/servers/localhost/zones');
    for (const zone of zones) {
      if (zone.name.startsWith('e2e-') && zone.name.endsWith('.test.')) {
        await deleteZone(zone.name.replace(/\.$/, ''));
      }
    }
  } catch {
    // PowerDNS may not be available, ignore errors
  }
}
