import { addChild, completePage, drawer, expect, formReady, login, openNode, pick, saveNode, test, treeLink } from './helpers.mjs'

test('only sees its own part of the tree', async ({ page }) => {
    await login(page, 'editor_chrooted')
    await expect(treeLink(page, 'Page level 3')).toBeVisible()
    for (const title of ['Page level 1', 'Main menu', 'Fields test node']) {
        await expect(treeLink(page, title)).toHaveCount(0)
    }

    const home = await page.goto('/rz-admin/nodes/edit/1/source/1')
    expect(home.status()).toBe(403)
})

test('writes an article in its own part of the tree', async ({ page }) => {
    await login(page, 'editor_chrooted')
    await addChild(page, 'Page level 3', 'Article', 'Article of the contributor')
    await expect(treeLink(page, 'Article of the contributor')).toBeVisible()
    await page.locator('.form-col-content .CodeMirror').click()
    await page.keyboard.type('Written by a contributor')
    await saveNode(page)
    await page.reload()
    await expect(page.locator('.form-col-content .CodeMirror')).toContainText('Written by a contributor')
})

test('finds and links nodes, except the drafts of other parts of the tree', async ({ page }) => {
    await login(page, 'editor_chrooted')
    await openNode(page, 'Page level 3')
    const { root, items } = drawer(page, 'nodeReferences')
    await root.getByRole('button', { name: 'Explorer' }).click()
    const explorer = page.locator('.widget-explorer')
    // Searched in the database for these users, with Solr for the others
    await explorer.getByRole('searchbox').fill('prefetch-page')
    await expect(explorer.locator('li', { hasText: 'prefetch-page' }).first()).toBeVisible()
    await explorer.getByRole('searchbox').fill('prefetch-unpublished')
    await expect(explorer.locator('li')).toHaveCount(0)
    await explorer.locator('.widget-explorer-close').click()

    await completePage(page, 'editor_chrooted')
    await pick(page, 'images')
    await pick(page, 'nodeReferences', 'Page level 4')
    await saveNode(page)
    await page.reload()
    await formReady(page)
    await expect(items).toHaveCount(2)
    await expect(items.last()).toContainText('Page level 4')
})
