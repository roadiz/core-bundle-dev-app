import { addChild, expect, login, openNode, saveNode, setStatus, test, titleField } from './helpers.mjs'

test('publishes an article, updates it, then takes it offline', async ({ page, request }) => {
    const response = (path) => request.get(`/api/web_response_by_path?path=${path}`)

    await login(page, 'publisher')
    await addChild(page, 'Page level 1', 'Article', 'Fresh news')
    const path = '/fresh-news'
    expect((await response(path)).status()).toBe(404)
    expect((await request.get(path)).status()).toBe(404)

    await setStatus(page, 'Published')
    await expect.poll(async () => (await response(path)).status()).toBe(200)
    expect((await (await response(path)).json()).item.title).toBe('Fresh news')

    // The public page, from the link of the back office
    await page.reload()
    await page.locator('.node-actions').filter({ has: page.locator('.uk-icon-rz-actions') }).hover()
    const popup = page.waitForEvent('popup')
    await page.locator('.public-url-link').click()
    const site = await popup
    await expect(site).toHaveURL(new RegExp(`${path}$`))
    await expect(site.locator('h1')).toContainText('Fresh news')
    await site.close()

    await titleField(page).fill('Corrected news')
    await saveNode(page)
    expect((await (await response(path)).json()).item.title).toBe('Corrected news')

    await setStatus(page, 'Draft')
    expect((await response(path)).status()).toBe(404)
})
