import { expect, PASSWORD, test } from './helpers.mjs'

const submit = async (page, password) => {
    await page.locator('input[name=username]').fill('persona_editor')
    await page.locator('input[name=password]').fill(password)
    // Leaving the page before its last request has answered is an uncaught error
    await page.waitForLoadState('networkidle')
    await page.getByRole('button', { name: 'Log in' }).click()
}

const logOut = async (page) => {
    await page.locator('#user-panel a[href$="/logout"]').click()
    await page.waitForURL('/')
}

test('refuses a wrong password, logs in, then logs out', async ({ page }) => {
    // The background image has its own scenario
    await page.route('**/css/login/image', (route) => route.fulfill({ json: {} }))

    // The login leads to the requested page
    await page.goto('/rz-admin/documents')
    await submit(page, 'wrong-password')
    await expect(page.locator('.uk-alert-danger')).toContainText('Invalid credentials')
    await submit(page, PASSWORD)
    await expect(page.getByRole('heading', { name: 'Documents', level: 1 })).toBeVisible()

    // A request in progress during the logout has its own scenario
    await page.waitForLoadState('networkidle')
    await logOut(page)
    await page.goto('/rz-admin/nodes')
    await expect(page.locator('input[name=password]')).toBeVisible()
})

// Known limit, expected to fail: the signed "Keep me logged in" cookie stays valid after a logout. Remove `.fail` once
// these cookies are stored in the database (Symfony `token_provider`).
test.fail('stays logged out when a request was in progress', async ({ page, context }) => {
    await page.route('**/css/login/image', (route) => route.fulfill({ json: {} }))
    await page.goto('/rz-admin/documents')
    await submit(page, PASSWORD) // "Keep me logged in" is checked by default
    await expect(page.getByRole('heading', { name: 'Documents', level: 1 })).toBeVisible()
    await page.waitForLoadState('networkidle')
    const cookie = (await context.cookies()).map(({ name, value }) => `${name}=${value}`).join('; ')
    await logOut(page)
    // Trees are often still loading: sent before the logout, handled after it
    await page.request.get('/rz-admin/ping', { headers: { cookie, 'X-Requested-With': 'XMLHttpRequest' } })

    await page.goto('/rz-admin/nodes')
    await expect(page.locator('input[name=password]')).toBeVisible()
})

test('shows the background image of the login page', async ({ page }) => {
    await page.goto('/rz-admin/login')
    await expect(page.locator('#splash-container')).toHaveClass(/visible/)
})
