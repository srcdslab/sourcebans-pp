/**
 * `includes/` (with the Composer libraries) and `configs/` are only read
 * from disk by PHP, so no URL inside them may answer. On the dev stack
 * the shipped `.htaccess` files do the work, like on a tarball install.
 */

import { expect, test } from '../../fixtures/auth.ts';
import { newAnonymousContext } from '../../pages/SubmitBanFlow.ts';

const INTERNAL_PATHS = [
    '/includes/Config.php',
    '/includes/vendor/autoload.php',
    '/includes/vendor/composer/installed.json',
    '/configs/permissions/web.json',
];

test('flow: includes/ and configs/ are not directly reachable', async ({ browser }, testInfo) => {
    const anon = await newAnonymousContext(browser, testInfo.project.use);
    try {
        const home = await anon.request.get('/index.php');
        expect(home.status()).toBe(200);

        for (const path of INTERNAL_PATHS) {
            const res = await anon.request.get(path);
            expect(res.status(), path).toBe(403);
        }
    } finally {
        await anon.close();
    }
});
