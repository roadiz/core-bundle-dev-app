import { addChild, expect, login, saveNode, test, titleField, treeLink, upload } from './helpers.mjs'

test.beforeEach(({ page }) => login(page, 'superadmin'))

test('opens the main pages without any JavaScript error', async ({ page }) => {
    test.setTimeout(180_000)
    // Uncaught errors are checked by the `page` fixture
    for (const path of [
        '/nodes', '/nodes/drafts', '/nodes/deleted', '/nodes/shadow', '/nodes/add/1', '/nodes/tree/main/1',
        '/nodes/edit/1', '/nodes/edit/1/source/1', '/nodes/edit/1/seo/1', '/nodes/edit/1/transtype', '/nodes/tree/1/1',
        '/nodes/realms/1', '/nodes/history/1', '/nodes/edit/59/source/1/attributes',
        '/documents', '/documents/embed', '/documents/upload', '/documents/orphans', '/folders', '/folders/add',
        '/tags', '/tags/edit/1', '/tags/edit/1/settings', '/tags/add', '/search',
        '/custom-forms', '/custom-forms/edit/1', '/custom-forms/fields/add/1', '/node-types', '/attributes', '/attributes/add',
        '/settings', '/settings/add', '/setting-groups', '/translations', '/translations/edit/1', '/redirections', '/redirections/add',
        '/realms', '/realms/add', '/webhooks', '/webhooks/add', '/users', '/users/edit/2', '/users/add', '/groups', '/history',
    ]) {
        const response = await page.goto(`/rz-admin${path}`)
        expect(response.status(), path).toBe(200)
        await expect(page.locator('#main-trees').getByRole('link', { name: 'Page level 1', exact: true }), path).toBeVisible()
    }
    // One form of each node type
    for (const id of [6, 7, 9, 10, 11, 12, 15, 16, 17, 38]) {
        const response = await page.goto(`/rz-admin/nodes/edit/${id}/source/1`)
        expect(response.status(), `node ${id}`).toBe(200)
        await expect(page.locator('node-source-edit-page'), `node ${id}`).toHaveClass(/content-tabs-ready/)
    }
})

test('translates an article and edits each language apart', async ({ page }) => {
    await addChild(page, 'Page level 1', 'Article', 'English article')
    await page.locator('.content-header a[href*="/nodes/translate/"]').click()
    await page.getByRole('button', { name: 'Translate' }).click()
    await expect(page.locator('h1')).toContainText('English article')
    await titleField(page).fill('Article français')
    await saveNode(page)

    await page.locator('.content-header a[href*="/source/1"]', { hasText: 'en' }).last().click()
    await expect(titleField(page)).toHaveValue('English article')
    await page.locator('.content-header a[href*="/source/2"]', { hasText: 'fr' }).last().click()
    await expect(titleField(page)).toHaveValue('Article français')
})

test('restores a former version of an article', async ({ page }) => {
    await addChild(page, 'Page level 1', 'Article', 'Version one')
    await titleField(page).fill('Version two')
    await saveNode(page)
    await titleField(page).fill('Version three')
    await saveNode(page)

    await page.reload()
    await page.locator('.node-actions').filter({ has: page.locator('.versions-nav') }).hover()
    await page.locator('.versions-nav a').nth(1).click()
    await expect(titleField(page)).toHaveValue('Version two')
    await page.locator('#revert-node-source-form button').click()
    await expect(page.locator('#revert-node-source-form')).toHaveCount(0)
    await expect(titleField(page)).toHaveValue('Version two')
})

test('moves a node by dragging it in the tree', async ({ page }) => {
    await addChild(page, 'Page level 2', 'Article', 'Moving article')
    const item = page.locator('#main-trees li').filter({ has: page.getByRole('link', { name: 'Moving article', exact: true }) }).last()
    const target = page.locator('#main-trees li').filter({ has: page.getByRole('link', { name: 'Page level 3', exact: true }) }).last()
    const from = await item.locator('.uk-nestable-handle').first().boundingBox()
    const to = await target.locator('.uk-nestable-handle').first().boundingBox()
    const response = page.waitForResponse((r) => r.url().includes('/ajax/nodes/position'))
    await page.mouse.move(from.x + 5, from.y + 5)
    await page.mouse.down()
    await page.mouse.move(to.x + 5, to.y + 2, { steps: 15 })
    await page.mouse.up()
    expect((await response).ok(), await (await response).text()).toBe(true)

    await page.reload()
    const titles = page.locator('#main-trees .nodetree-element-name').filter({ hasText: /^\s*(Page level 3|Moving article)\s*$/ })
    await expect(titles).toHaveText([/Moving article/, /Page level 3/])
})

test('throws an article away, then takes it out of the trash', async ({ page }) => {
    await addChild(page, 'Page level 1', 'Article', 'Trashed article')
    await page.getByRole('button', { name: 'Delete node' }).click()
    await page.locator('.content-delete button[type=submit]').click()
    await expect(treeLink(page, 'Trashed article')).toHaveCount(0)

    await page.goto('/rz-admin/nodes/deleted')
    await page.getByRole('link', { name: 'Trashed article' }).first().click()
    await page.locator('.actions-menu').getByRole('button', { name: 'Undelete' }).click()
    await expect(page.locator('h1')).toContainText('Undelete node')
    await page.getByRole('button', { name: 'Undelete' }).click()
    await expect(treeLink(page, 'Trashed article')).toBeVisible()
})

test('crops a PNG image', async ({ page }) => {
    await upload(page, 'cropped.png')
    await page.locator('.content a[href*="/documents/edit/"]').first().click()
    await page.getByRole('link', { name: 'Adjust' }).click()
    await expect(page.locator('.cropper-container')).toBeVisible()

    await page.locator('.toolbar .uk-icon-crop').click()
    const box = await page.locator('.cropper-container').boundingBox()
    const [x, y] = [box.x + box.width / 2, box.y + box.height / 2]
    await page.mouse.move(x - 40, y - 40)
    await page.mouse.down()
    await page.mouse.move(x + 40, y + 40, { steps: 5 })
    await page.mouse.up()
    await page.locator('.toolbar .uk-icon-check').click()
    const response = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/documents/adjust/'))
    await page.locator('.toolbar .uk-icon-floppy-o').click()
    const { imageWidth, imageHeight } = await (await response).json()
    expect(imageWidth).toBeLessThan(180)
    expect(imageHeight).toBeLessThan(180)
})

test('edits a setting in the list', async ({ page }) => {
    await page.goto('/rz-admin/settings/add')
    await page.getByLabel('Name').fill('browser_setting')
    await page.locator('.actions-menu button.uk-button-success').click()
    await page.goto('/rz-admin/settings')
    const row = page.locator('.setting-row', { hasText: 'browser_setting' })
    await row.locator('input[type=text]').fill('Edited in the list')
    const response = page.waitForResponse((r) => r.request().method() === 'POST')
    await row.locator('.uk-button-settings-save').click()
    expect((await response).ok()).toBe(true)
    await page.reload()
    await expect(row.locator('input[type=text]')).toHaveValue('Edited in the list')
})
