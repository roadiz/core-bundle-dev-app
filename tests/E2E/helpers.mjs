import { readFileSync } from 'node:fs'
import { test as base, expect } from '@playwright/test'

export { expect }

/** Any uncaught JavaScript error fails the running scenario. */
export const test = base.extend({
    page: async ({ page }, use) => {
        const errors = []
        page.on('pageerror', (error) => errors.push(`${page.url()}: ${error.stack ?? error}`))
        await use(page)
        expect(errors, 'uncaught JavaScript errors').toEqual([])
    },
})

export const PASSWORD = 'persona-test-password'

/**
 * Opens the back office as a persona of src/Story/PersonaStory.php, without going through the login page: auth.spec.mjs
 * tests it.
 */
export async function login(page, persona) {
    const response = await page.request.get('/rz-admin/login')
    const html = await response.text()
    await page.request.post('/rz-admin/login', {
        // Sent by browsers, and checked by the stateless CSRF protection
        headers: { origin: new URL(response.url()).origin },
        form: {
            username: `persona_${persona}`,
            password: PASSWORD,
            _csrf_token: html.match(/name="_csrf_token" value="([^"]+)"/)[1],
        },
    })
    await page.goto('/rz-admin')
    await expect(page.getByRole('heading', { name: `Hello, persona_${persona}` })).toBeVisible()
}

/** Resolves once the scripts of the node-source form run: earlier, the browser would send the form itself. */
export const formReady = (page) => expect(page.locator('node-source-edit-page')).toHaveClass(/content-tabs-ready/)

/** Opens the edit page of a node from the node tree. */
export async function openNode(page, title) {
    await treeLink(page, title).click()
    await expect(page.locator('h1')).toContainText(title)
    await formReady(page)
}

/** Saves the form of a node-source with its button; resolves once the server answered. */
export async function saveNode(page, status = 200) {
    await formReady(page)
    const response = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/nodes/edit/'))
    await page.locator('[data-action-save="#edit-node-source-form"]').click()
    expect((await response).status(), await (await response).text()).toBe(status)
}

/** Drawer of a node-source field, by node-type field name. */
export const drawer = (page, field) => {
    const root = page.locator(`#edit-node-source-form .form-col-${field}`)
    return { root, items: root.locator('.drawer-widget-sortable li') }
}

/** Uploads an image through the upload page and leaves the browser on the documents list. */
export async function upload(page, name) {
    await page.goto('/rz-admin/documents/upload')
    const response = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/upload'))
    await page.locator('.dz-hidden-input').setInputFiles({
        name,
        mimeType: 'image/png',
        // The name after the image: a file with a known hash is not stored twice.
        buffer: Buffer.concat([
            readFileSync(new URL('../../lib/RoadizRozierBundle/public/apple-touch-icon.png', import.meta.url)),
            Buffer.from(name),
        ]),
    })
    expect((await response).ok()).toBe(true)
    await page.goto('/rz-admin/documents')
}

/**
 * Links an item to a drawer through its explorer: opens it, searches, picks the result, closes it.
 * Without search, picks the first item: nodes are searched with Solr, which does not run here.
 */
export async function pick(page, field, search = null) {
    const { root, items } = drawer(page, field)
    const explorer = page.locator('.widget-explorer')
    const count = await items.count()
    await root.getByRole('button', { name: 'Explorer' }).click()
    await expect(explorer.locator('li').first()).toBeVisible()
    if (search) {
        await explorer.getByRole('searchbox').fill(search)
        await expect(explorer.locator('li')).toHaveCount(1)
    }
    await explorer.locator('li').first().hover()
    await explorer.locator('li .link-button').first().click()
    await expect(items).toHaveCount(count + 1)
    await explorer.locator('.widget-explorer-close').click()
    await expect(explorer).toBeHidden()
}

/** Fills the required fields of a `Page` node, empty in the fixtures. Editors can only reference their own user. */
export async function completePage(page, persona) {
    await pick(page, 'nodeReferences')
    await pick(page, 'users', `persona_${persona}@`)
    await pick(page, 'folderReferences', 'visible')
    await pick(page, 'mainUser', `persona_${persona}@`)
}

/** Opens a node, then creates a child with the form reached from its actions menu. */
export async function addChild(page, parent, type, title) {
    await openNode(page, parent)
    await page.locator('.node-actions').filter({ has: page.locator('.uk-icon-rz-actions') }).hover()
    await page.getByRole('link', { name: 'Add child' }).click()
    const form = page.locator('#add-node-form')
    await form.getByRole('textbox', { name: 'Title' }).fill(title)
    await form.getByLabel('Node-type').selectOption({ label: type })
    await page.locator('[data-action-save="#add-node-form"]').click()
    await expect(page.locator('h1')).toContainText(title)
    await formReady(page)
}

/** Changes the status of the opened node with the statuses menu. */
export async function setStatus(page, status) {
    await page.locator('.node-statuses').hover()
    const response = page.waitForResponse((r) => r.url().includes('/ajax/nodes/statuses'))
    await page.locator('.node-statuses-item', { hasText: status }).click()
    expect((await response).ok()).toBe(true)
}

/** Title field of the node-source form. */
export const titleField = (page) => page.locator('#source_base_title')

/** Link of a node in the main tree. */
export const treeLink = (page, title) => page.locator('#main-trees').getByRole('link', { name: title, exact: true })
