"""Run with Playwright against the local development UI preview."""

import argparse
from pathlib import Path
from playwright.sync_api import sync_playwright, expect

parser = argparse.ArgumentParser()
parser.add_argument('--url', default='http://127.0.0.1:8765')
parser.add_argument('--chromium', default='/usr/bin/chromium')
parser.add_argument('--screenshots', type=Path)
args = parser.parse_args()
base = args.url.rstrip('/')
output = args.screenshots
if output:
    output.mkdir(parents=True, exist_ok=True)
screens = ['standard', 'exercise', 'admin', 'components', '404']
shots = {
    ('standard', 390): 'standard-mobile',
    ('standard', 1440): 'standard-desktop',
    ('exercise', 390): 'exercise',
    ('exercise', 1440): 'exercise-desktop',
    ('admin', 390): 'admin-mobile',
    ('admin', 1440): 'admin-desktop',
    ('components', 1440): 'components',
}
with sync_playwright() as playwright:
    browser = playwright.chromium.launch(executable_path=args.chromium)
    page = browser.new_page()
    external, failed, js_errors = [], [], []
    page.on('request', lambda req: external.append(req.url) if not req.url.startswith(base + '/') and not req.url.startswith('data:') else None)
    page.on('requestfailed', lambda req: failed.append((req.url, req.failure)))
    page.on('pageerror', lambda error: js_errors.append(str(error)))
    for width in (320, 375, 390, 768, 1024, 1440):
        page.set_viewport_size({'width': width, 'height': 920})
        for screen in screens:
            response = page.goto(f'{base}/_dev/ui/{screen}', wait_until='networkidle')
            assert response.status == (404 if screen == '404' else 200), (width, screen, response.status)
            assert page.evaluate('document.documentElement.scrollWidth === innerWidth'), (width, screen)
            expect(page.locator('h1')).to_have_count(1)
            if width == 390 and screen in ('standard', 'exercise', 'admin'):
                brand = page.locator('header img.ui-brand-image')
                expect(brand).to_be_visible()
                assert brand.evaluate('img => img.naturalWidth > 0 && img.alt.trim() !== ""')
                icon = page.locator('link[rel="icon"]')
                assert icon.evaluate('''async el => {
                    const img = new Image();
                    img.src = el.href;
                    await img.decode();
                    return img.naturalWidth === 64 && img.naturalHeight === 64;
                }''')
            if screen in ('standard', 'components'):
                nav = page.locator('.ui-bottom-nav')
                if width < 768:
                    expect(nav).to_be_visible()
                    assert nav.bounding_box()['height'] >= 44
                    assert nav.bounding_box()['y'] + nav.bounding_box()['height'] <= 921
                    page.evaluate('window.scrollTo(0, document.body.scrollHeight)')
                    last = page.locator('main a, main button').last.bounding_box()
                    assert last['y'] + last['height'] <= nav.bounding_box()['y'], (width, screen, last)
                    page.evaluate('window.scrollTo(0, 0)')
                else:
                    expect(nav).to_be_hidden()
            shot = shots.get((screen, width))
            if shot and output:
                page.screenshot(path=output / (shot + '.png'), full_page=screen != 'standard', animations='disabled')
        print(f'{width}px — 5 screens OK')

    # Double text size, then repeat reflow at half the desktop viewport width.
    page.set_viewport_size({'width': 640, 'height': 720})
    for screen in screens:
        page.goto(f'{base}/_dev/ui/{screen}')
        page.add_style_tag(content='html { font-size: 200%; }')
        assert page.evaluate('document.documentElement.scrollWidth === innerWidth'), ('200%', screen)
        assert page.locator('h1').is_visible()
    print('200% text scaling / 640px — 5 screens OK')

    page.set_viewport_size({'width': 320, 'height': 640})
    page.goto(f'{base}/_dev/ui/components')
    page.keyboard.press('Tab')
    expect(page.get_by_text('本文へ移動')).to_be_focused()
    page.keyboard.press('Enter')
    expect(page.locator('main')).to_be_focused()
    dangerous = page.get_by_role('button', name='公開停止を確認')
    dangerous.focus()
    assert dangerous.evaluate("(el) => getComputedStyle(el).outlineStyle === 'solid'")
    page.keyboard.press('Enter')
    dialog = page.get_by_role('dialog')
    expect(dialog).to_be_visible()
    expect(dialog.get_by_role('button', name='キャンセル')).to_be_focused()
    page.keyboard.press('Escape')
    expect(dialog).to_be_hidden()
    expect(dangerous).to_be_focused()

    page.get_by_label('資格名（必須）').fill('ITパスポート')
    page.get_by_label('旧版も含める').check()
    page.get_by_role('button', name='送信する').click()
    expect(page.get_by_role('status').filter(has_text='サンプルフォームを確認しました')).to_be_visible()
    page.get_by_role('link', name='次へ').click()
    expect(page.get_by_text('2 / 2ページ')).to_be_visible()
    page.goto(f'{base}/_dev/ui/standard')
    search = page.get_by_role('searchbox', name='資格名・略称')
    search.fill('基本情報')
    search.press('Enter')
    expect(page.get_by_role('heading', name='基本情報技術者')).to_be_visible()
    expect(page.get_by_role('heading', name='ITパスポート')).to_have_count(0)
    page.goto(f'{base}/_dev/ui/admin')
    page.get_by_text('管理メニュー', exact=True).click()
    expect(page.get_by_role('navigation', name='管理メニュー').get_by_text('管理者アカウント管理')).to_be_visible()
    page.goto(f'{base}/_dev/ui/exercise')
    page.get_by_label('完全性').check()
    expect(page.get_by_label('完全性')).to_be_checked()
    page.get_by_role('button', name='終了', exact=True).click()
    expect(page.get_by_role('dialog')).to_be_visible()
    assert not external and not failed and not js_errors, (external, failed, js_errors)
    print('Keyboard, focus, dialog, CSRF form/flash, pagination, sample search, mobile admin and selection OK')
