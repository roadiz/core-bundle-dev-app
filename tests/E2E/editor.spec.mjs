import { addChild, completePage, drawer, expect, formReady, login, openNode, pick, saveNode, test, titleField, treeLink, upload } from './helpers.mjs'

test.beforeEach(({ page }) => login(page, 'editor'))

test('writes a new article and saves it with the keyboard', async ({ page }) => {
    await addChild(page, 'Page level 1', 'Article', 'Draft of the editor')
    await titleField(page).fill('Renamed by the editor')
    await page.locator('.form-col-content .CodeMirror').click()
    await page.keyboard.type('Some **bold** words')

    const response = page.waitForResponse((r) => r.request().method() === 'POST' && r.url().includes('/nodes/edit/'))
    await page.keyboard.press('Control+s')
    expect((await response).status()).toBe(200)
    await expect(page.locator('.uk-notify-message').first()).toContainText('has been updated')
    await expect(treeLink(page, 'Renamed by the editor')).toBeVisible()

    await page.reload()
    await expect(titleField(page)).toHaveValue('Renamed by the editor')
    await expect(page.locator('.form-col-content .CodeMirror')).toContainText('Some **bold** words')
})

test('shows the errors of a form without losing its values', async ({ page }) => {
    await openNode(page, 'Page level 5')
    await page.getByLabel('Overtitle').fill('Typed before the error')
    await saveNode(page, 422)
    await expect(page.locator('.form-col-mainUser .error-message')).toBeVisible()
    await expect(page.getByLabel('Overtitle')).toHaveValue('Typed before the error')

    await completePage(page, 'editor')
    await pick(page, 'images', 'prefetch_first')
    await saveNode(page)
    await expect(page.locator('.error-message')).toHaveCount(0)
    await page.reload()
    await expect(page.getByLabel('Overtitle')).toHaveValue('Typed before the error')
})

test('links the same document to two fields of a page', async ({ page }) => {
    await upload(page, 'shared.png')
    await openNode(page, 'Page level 4')
    await completePage(page, 'editor')

    await pick(page, 'images', 'shared')
    await page.getByRole('tab', { name: 'Images' }).click()
    // Dragged this time, from the explorer to the drawer
    const { root, items } = drawer(page, 'pictures')
    await root.getByRole('button', { name: 'Explorer' }).click()
    await page.locator('.widget-explorer').getByRole('searchbox').fill('shared')
    await expect(page.locator('.widget-explorer li')).toHaveCount(1)
    await page.locator('.widget-explorer li').dragTo(root.locator('.drawer-widget-sortable'))
    await expect(items).toHaveCount(1)
    await saveNode(page)

    await page.reload()
    await expect(drawer(page, 'images').items).toHaveText([/shared\.png/])
    await expect(drawer(page, 'pictures').items).toHaveText([/shared\.png/])
})

test('uploads, sorts and removes the images of an article', async ({ page }) => {
    await upload(page, 'scarlet.png')
    await upload(page, 'emerald.png')
    await upload(page, 'turquoise.png')
    // The thumbnail is a real image, resized by the server
    const thumbnail = page.locator('.documents-list img, .document-item img').first()
    await expect.poll(() => thumbnail.evaluate((img) => img.naturalWidth)).toBeGreaterThan(0)

    await addChild(page, 'Page level 1', 'Article', 'Article with images')
    const { items } = drawer(page, 'images')
    for (const name of ['scarlet', 'emerald', 'turquoise']) await pick(page, 'images', name)
    await items.nth(2).dragTo(items.nth(0))
    await expect(items).toHaveText([/turquoise/, /scarlet/, /emerald/])
    await items.nth(1).hover()
    await items.nth(1).locator('.uk-button-danger').click()
    await expect(items).toHaveText([/turquoise/, /emerald/])
    await saveNode(page)

    await page.reload()
    await expect(items).toHaveText([/turquoise/, /emerald/])
})

test('keeps linked items when saving before they are loaded', async ({ page }) => {
    await upload(page, 'slow.png')
    await addChild(page, 'Page level 1', 'Article', 'Article saved too early')
    await pick(page, 'images', 'slow')
    await pick(page, 'relatedArticle')
    await saveNode(page)

    const list = /\/ajax\/(documents|nodes)\/list/
    await page.route(list, () => {}) // never answered
    await page.reload({ waitUntil: 'commit' })
    await expect(page.locator('node-source-edit-page')).toHaveClass(/content-tabs-ready/)
    await titleField(page).fill('Article saved early')
    await saveNode(page)

    await page.unroute(list)
    await page.reload()
    await expect(titleField(page)).toHaveValue('Article saved early')
    await expect(drawer(page, 'images').items).toHaveText([/slow/])
    await expect(drawer(page, 'relatedArticle').items).toHaveCount(1)
})

test('adds a block to a page from its form', async ({ page }) => {
    await openNode(page, 'Page level 1')
    const blocks = page.locator('[data-children-nodes-widget] .nodetree-element')
    const count = await blocks.count()
    await page.locator('.children-nodes-quick-creation > .uk-button').click()
    await page.locator('.children-nodes-quick-creation [data-children-node-type=BasicBlock]').click()
    await expect(blocks).toHaveCount(count + 1)

    await blocks.last().getByRole('link').click()
    await expect(page.locator('h1')).toContainText('Basic Block')
    await formReady(page)
    await titleField(page).fill('Block of the editor')
    await saveNode(page)
    await openNode(page, 'Page level 1')
    await expect(blocks.last()).toContainText('Block of the editor')
})

test('tags a node with the tag explorer', async ({ page }) => {
    await addChild(page, 'Page level 1', 'Article', 'Tagged article')
    await page.locator('.node-navbar-navigation').getByRole('link', { name: 'Tags' }).click()
    const tags = page.locator('.drawer-widget-sortable li')
    const explorer = page.getByRole('button', { name: 'Explorer' })
    await expect(explorer).toHaveCount(1) // two on the previous page
    await explorer.click()
    await page.locator('.widget-explorer li', { hasText: 'devops' }).first().click()
    await expect(tags).toHaveCount(1)
    await page.locator('.actions-menu button.uk-button-success').click()
    await expect(page.locator('.uk-notify-message').first()).toBeVisible()
    await page.reload()
    await expect(tags).toHaveText([/devops/])
})

test('can neither publish nor open the pages of administrators', async ({ page }) => {
    await addChild(page, 'Page level 1', 'Article', 'Never published')
    await page.locator('.node-statuses').hover()
    await expect(page.locator('.node-statuses-item')).toHaveText([/Draft/])

    await expect(page.locator('#admin-menu a[href$="/rz-admin/users"]')).toHaveCount(0)
    const response = await page.goto('/rz-admin/users')
    expect(response.status()).toBe(403)
})

test('leaves an empty country empty', async ({ page }) => {
    await openNode(page, 'Page level 4')
    // Whatever the list shows is saved with the rest of the form
    await expect(page.locator('select[name="source[country]"]')).toHaveValue('')
})
