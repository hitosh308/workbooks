"""Run the development preview in Chromium with the candidate video request intercepted."""
import argparse
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright


def run(base_url, screenshots, executable):
    screenshots.mkdir(parents=True, exist_ok=True)
    origin = urlsplit(base_url).netloc
    preview = base_url.rstrip("/") + "/_dev/questions/"
    external = []
    errors = []

    def intercept(route):
        url = route.request.url
        if urlsplit(url).netloc == origin:
            route.continue_()
        else:
            external.append(url)
            route.abort()

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(executable_path=executable, args=["--no-sandbox"])
        print(f"Chromium {browser.version}")
        mobile = browser.new_context(viewport={"width": 360, "height": 800}, is_mobile=True, has_touch=True)
        mobile.route("**/*", intercept)
        page = mobile.new_page()
        page.on("pageerror", lambda error: errors.append(str(error)))

        response = page.goto(preview + "single", wait_until="networkidle")
        assert response.ok and response.headers["cache-control"] == "no-store, private"
        expect(page.locator("math")).to_have_count(3)
        expect(page.locator("table")).to_be_visible()
        expect(page.locator("pre code.language-php")).to_contain_text("余りがゼロなら偶数")
        expect(page.get_by_alt_text("処理の流れを示す模式図")).to_be_visible()
        assert page.get_by_alt_text("処理の流れを示す模式図").evaluate("(img) => img.naturalWidth") > 0
        assert not page.locator("iframe, [data-question-video], .ui-bottom-nav").count()
        source = response.text()
        for secret in ("dev007-pair.png", "is_correct", "youtube-nocookie", "選択肢別の解説"):
            assert secret not in source
        assert not external
        assert page.evaluate("document.documentElement.scrollWidth === window.innerWidth")
        page.locator("pre code.language-php").evaluate("(code) => code.textContent += 'W'.repeat(350)")
        assert page.locator("pre").evaluate("(pre) => pre.scrollWidth > pre.clientWidth")
        assert page.evaluate("document.documentElement.scrollWidth === window.innerWidth")
        page.reload(wait_until="networkidle")
        order = page.locator('input[name="selected"]').evaluate_all("(items) => items.map((item) => item.value)")
        page.reload(wait_until="networkidle")
        assert order == page.locator('input[name="selected"]').evaluate_all("(items) => items.map((i) => i.value)")
        page.screenshot(path=screenshots / "01-question-mobile.png", full_page=True)

        page.locator('input[name="selected"][value="11"]').check()
        page.locator('input[name="confidence"][value="HIGH"]').check()
        page.get_by_role("button", name="回答する").click()
        expect(page.get_by_text("正解", exact=True)).to_be_visible()
        expect(page.get_by_text("根拠資料", exact=True)).to_be_visible()
        expect(page.get_by_alt_text("4個を2個ずつに分けた図")).to_be_visible()
        assert not page.locator('iframe, input[name="confidence"]').count()
        page.wait_for_load_state("networkidle")
        assert not external
        page.screenshot(path=screenshots / "02-explanation-mobile.png", full_page=True)

        button = page.get_by_role("button", name="外部動画を読み込む")
        with page.expect_request("https://www.youtube-nocookie.com/embed/*"):
            button.click()
        assert external == ["https://www.youtube-nocookie.com/embed/aqz-KE-bpKQ"]
        expect(page.locator("iframe")).to_have_count(1)
        expect(page.get_by_text("根拠資料", exact=True)).to_be_visible()

        page.set_viewport_size({"width": 640, "height": 320})
        page.goto(preview + "fixed?shuffle=off")
        page.locator("html").evaluate("el => el.style.fontSize = '200%'")
        expect(page.locator("html")).to_have_css("font-size", "32px")
        assert page.evaluate("document.documentElement.scrollWidth === innerWidth")
        expect(page.get_by_text("2件選んでください。", exact=True)).to_be_visible()
        expect(page.locator('input[name="selected[]"]')).to_have_count(5)
        page.keyboard.press("Tab")
        expect(page.get_by_role("link", name="本文へ移動")).to_be_focused()
        page.keyboard.press("Enter")
        expect(page.locator("main")).to_be_focused()
        choice = page.locator('input[value="21"]')
        submit = page.get_by_role("button", name="回答する")

        def tab_to(target):
            for _ in range(25):
                page.keyboard.press("Tab")
                if target.evaluate("el => el === document.activeElement"):
                    break
            expect(target).to_be_focused()
            expect(target).to_be_in_viewport()
            expect(target).to_have_css("outline-style", "solid")

        tab_to(choice)
        page.keyboard.press("Space")
        expect(choice).to_be_checked()
        tab_to(submit)
        with page.expect_response(lambda item: item.request.method == "POST") as invalid:
            page.keyboard.press("Enter")
        assert invalid.value.status == 422
        expect(page.get_by_role("alert")).to_be_visible()
        expect(page.get_by_role("alert")).to_contain_text("選択肢を2件選んでください。")
        page.set_viewport_size({"width": 360, "height": 800})
        page.screenshot(path=screenshots / "03-validation-mobile.png", full_page=True)
        page.locator('input[value="21"]').check()
        page.locator('input[value="22"]').check()
        page.get_by_role("button", name="回答する").click()
        expect(page.get_by_text("不正解", exact=True)).to_be_visible()

        page.goto(preview + "multiple")
        expect(page.get_by_text("該当するものをすべて選んでください。", exact=True)).to_be_visible()
        page.locator('input[value="31"]').check()
        page.get_by_role("button", name="回答する").click()
        expect(page.get_by_text("不正解", exact=True)).to_be_visible()

        page.route("**/dev007-diagram.png*", lambda route: route.abort())
        page.goto(preview + "save-failure")
        expect(page.get_by_text("画像を表示できません。処理の流れを示す模式図")).to_be_visible()
        page.locator('input[value="51"]').check()
        page.get_by_role("button", name="回答する").click()
        expect(page.get_by_text("模擬保存に失敗しました。")).to_be_visible()
        assert not page.locator("[data-question-video], iframe").count()

        page.goto(preview + "unsubmitted")
        page.locator('input[value="61"]').check()
        page.get_by_role("button", name="回答する").click()
        expect(page.get_by_text("テストの回答を模擬保存しました。提出前です。")).to_be_visible()
        assert not page.locator("[data-question-video], iframe").count()

        desktop = browser.new_context(viewport={"width": 1280, "height": 900})
        desktop.route("**/*", intercept)
        isolated = desktop.new_page()
        isolated.goto(preview + "single")
        expect(isolated.get_by_role("button", name="回答する")).to_be_visible()
        assert not isolated.locator("[data-question-video], iframe").count()
        def invalid_math(route):
            response = route.fetch()
            html = response.text().replace(
                'data-math="inline">n</code>', 'data-math="inline">\\invalidCommand</code>', 1
            )
            route.fulfill(response=response, body=html)

        isolated.route("**/single?invalid-math-fixture=1", invalid_math)
        isolated.goto(preview + "single?invalid-math-fixture=1")
        expect(isolated.locator('code[title="数式を表示できません。"]')).to_have_count(1)
        expect(isolated.locator("math")).to_have_count(2)
        expect(isolated.get_by_role("button", name="回答する")).to_be_visible()
        isolated.goto(preview + "true-false")
        expect(isolated.locator('input[name="selected"]')).to_have_count(2)
        isolated.locator('input[value="41"]').check()
        isolated.get_by_role("button", name="回答する").click()
        expect(isolated.get_by_text("正解", exact=True)).to_be_visible()
        assert not errors, errors
        assert len(external) == 1, external
        print("PASS: mobile and desktop SSR, grading, session isolation, MathML, images, deferred video request")
        browser.close()


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base-url", default="http://127.0.0.1:8767")
    parser.add_argument("--screenshots", type=Path, required=True)
    parser.add_argument("--chromium")
    args = parser.parse_args()
    run(args.base_url, args.screenshots, args.chromium)
