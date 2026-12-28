import { type APIRequestContext } from '@playwright/test';
import crypto from 'crypto';
import { execute, queryOne } from './db';
import { hashApiKey } from './secrets';

const BASE_URL = 'https://nimisto.local';

export interface ApiClient {
  get(path: string): Promise<any>;
  post(path: string, data?: any): Promise<any>;
  put(path: string, data?: any): Promise<any>;
  del(path: string): Promise<any>;
  getRaw(path: string): Promise<Response>;
}

interface Response {
  status: number;
  body: any;
  headers: Record<string, string>;
}

export function createApiClient(request: APIRequestContext, apiKey: string): ApiClient {
  const headers = {
    'Authorization': `Bearer ${apiKey}`,
    'Content-Type': 'application/json',
    'Accept': 'application/json',
  };

  async function makeRequest(method: string, path: string, data?: any): Promise<Response> {
    const url = `${BASE_URL}${path}`;
    const opts: any = {
      headers,
      ignoreHTTPSErrors: true,
    };
    if (data) {
      opts.data = data;
    }

    let response;
    switch (method) {
      case 'GET':
        response = await request.get(url, opts);
        break;
      case 'POST':
        response = await request.post(url, opts);
        break;
      case 'PUT':
        response = await request.put(url, opts);
        break;
      case 'DELETE':
        response = await request.delete(url, opts);
        break;
      default:
        throw new Error(`Unknown method: ${method}`);
    }

    let body: any = null;
    const contentType = response.headers()['content-type'] || '';
    if (contentType.includes('application/json')) {
      try {
        body = await response.json();
      } catch {
        body = null;
      }
    }

    return {
      status: response.status(),
      body,
      headers: response.headers(),
    };
  }

  return {
    get: (path) => makeRequest('GET', path).then(r => r.body),
    post: (path, data) => makeRequest('POST', path, data).then(r => r.body),
    put: (path, data) => makeRequest('PUT', path, data).then(r => r.body),
    del: (path) => makeRequest('DELETE', path).then(r => r.body),
    getRaw: (path) => makeRequest('GET', path),
  };
}

/**
 * Create an API key directly in the database and return the plaintext key.
 */
export async function createApiKey(
  userId: number,
  opts: { name?: string; permissions?: string[] } = {}
): Promise<string> {
  const plaintext = `nim_e2e_${crypto.randomBytes(24).toString('hex')}`;
  const hash = hashApiKey(plaintext);
  const name = opts.name || 'E2E Test Key';
  const permissions = JSON.stringify(opts.permissions || ['zones.read', 'zones.write', 'records.read', 'records.write']);

  await execute(
    `INSERT INTO api_keys (user_id, name, key_hash, key_prefix, permissions, created_at) VALUES (?, ?, ?, ?, ?, NOW())`,
    [userId, name, hash, plaintext.substring(0, 8), permissions]
  );

  return plaintext;
}

/**
 * Delete test API keys.
 */
export async function cleanupApiKeys(userId: number) {
  await execute(`DELETE FROM api_keys WHERE user_id = ? AND name LIKE 'E2E%'`, [userId]);
}
