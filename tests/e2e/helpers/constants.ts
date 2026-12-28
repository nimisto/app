import path from 'path';

export const AUTH_DIR = path.resolve(__dirname, '..', '.auth');
export const ADMIN_STATE = path.join(AUTH_DIR, 'admin.json');
export const USER_STATE = path.join(AUTH_DIR, 'user.json');
export const BASE_URL = 'https://nimisto.local';
export const TEST_PASSWORD = 'E2eTestPass123!';
export const TEST_EMAIL_DOMAIN = '@e2e-test.local';
export const TEST_ZONE_SUFFIX = '.test';
