"""Exercise category administration and public icons on the isolated browser runner."""
import os
from pathlib import Path

from playwright.sync_api import expect

from browser import sql


def verify(origin, container, owner, password, admin, anonymous):
    base = origin + "/admin/categories"
    code = "category-browser-parent"
    name = "分野管理の隔離試験"
    child_code = "category-browser-child"

    def assert_no_overflow(page):
        assert page.evaluate("document.documentElement.scrollWidth <= window.innerWidth")

    def screenshot(page, name):
        if folder := os.environ.get("DEV008_SCREENSHOTS"):
            page.screenshot(path=Path(folder) / ("imp-adm-003-a-" + name + ".png"), full_page=True)

    def form(page):
        return page.locator("main form").evaluate("form => Object.fromEntries(new FormData(form))")

    def post(page, path, fields, status):
        result = page.request.post(path, form=fields, max_redirects=0)
        assert result.status == status, (result.status, result.text()[:1000])
        assert "no-store" in result.headers["cache-control"]
        return result.text()

    def identity(page):
        page.get_by_label("操作理由").select_option("correction")
        page.get_by_label("現在のパスワード").fill(password)

    def create(key, title, *, parent="", icon="標準", status="DRAFT"):
        assert owner.goto(base + "/create").ok
        owner.get_by_label("分野コード").fill(key)
        owner.get_by_label("分野名").fill(title)
        owner.get_by_label("表示順").fill("8")
        owner.get_by_label("親分野").select_option(parent)
        owner.get_by_label("公開状態").select_option(status)
        owner.get_by_role("radio", name=icon, exact=True).check()
        owner.get_by_role("button", name="保存する").click()
        dialog = owner.get_by_role("dialog")
        identity(dialog)
        with owner.expect_navigation() as navigation:
            dialog.get_by_role("button", name="保存する").click()
        assert navigation.value.ok, owner.locator("main").inner_text()
        expect(owner.get_by_role("heading", name=title, exact=True)).to_be_visible()
        return sql(container, f"SELECT id FROM categories WHERE code='{key}'").strip()

    assert anonymous.goto(base).status == 401
    assert anonymous.goto(origin + "/admin/login").ok
    anonymous_csrf = anonymous.locator('[name="_csrfToken"]').first.input_value()
    assert admin.goto(base).ok
    expect(admin.get_by_role("link", name="分野を登録")).to_have_count(0)
    expect(admin.get_by_role("link", name="編集", exact=True)).to_have_count(0)
    assert admin.goto(base + "/create").status == 403
    assert admin.goto(origin + "/admin/imports").ok
    admin_csrf = admin.locator('[name="_csrfToken"]').first.input_value()
    assert owner.goto(base + "/create").ok
    fields = form(owner) | {"code": code, "name": name, "reason": "correction", "current": password}
    post(anonymous, base + "/create", fields | {"_csrfToken": anonymous_csrf}, 401)
    post(admin, base + "/create", fields | {"_csrfToken": admin_csrf}, 403)
    post(owner, base + "/create", {key: value for key, value in fields.items() if key != "_csrfToken"}, 403)
    post(owner, base + "/create", fields | {"current": "wrong-category-password"}, 401)
    post(owner, base + "/create", fields | {"icon_key": "<svg/>"}, 422)
    assert sql(container, f"SELECT COUNT(*) FROM categories WHERE code='{code}'").strip() == "0"

    root = create(code, name, icon="AI", status="PUBLISHED")
    child = create(child_code, "隔離子分野", parent=root)
    assert sql(container, f"SELECT icon_key FROM categories WHERE id={child}").strip() == "NULL"
    assert owner.goto(base + "?q=" + code.upper()).ok
    expect(owner.get_by_role("heading", name=name)).to_be_visible()
    expect(owner.get_by_role("heading", name="隔離子分野")).to_have_count(0)
    expect(owner.locator(f'a[href="/admin/categories/delete/{root}"]')).to_have_count(0)
    card = owner.locator("main article")
    expect(card).to_contain_text("公開中")
    expect(card.locator('[data-category-icon="ai"]')).to_be_visible()
    owner.get_by_label("分野名・コード").fill(name)
    owner.get_by_role("button", name="検索").click()
    expect(owner.get_by_role("heading", name=name, exact=True)).to_be_visible()
    assert owner.goto(base).ok
    for width in (320, 390, 1280):
        owner.set_viewport_size({"width": width, "height": 900})
        assert_no_overflow(owner)
        if width != 320:
            screenshot(owner, f"list-{width}")

    edit = base + "/edit/" + root
    assert owner.goto(edit).ok
    expect(owner.locator('[name="code"]')).to_have_count(0)
    expect(owner.get_by_role("radio", name="AI", exact=True)).to_be_checked()
    owner.get_by_role("radio", name="IT", exact=True).check()
    expect(owner.locator("[data-category-icon-preview] [data-category-icon=it]")).to_be_visible()
    expect(owner.get_by_text("選択中のアイコン「IT」")).to_be_visible()
    for width in (1280, 390):
        owner.set_viewport_size({"width": width, "height": 900})
        assert_no_overflow(owner)
        screenshot(owner, f"editor-{width}")
    fields = form(owner) | {"reason": "correction", "current": password}
    post(admin, edit, fields | {"_csrfToken": admin_csrf}, 403)
    post(owner, edit, fields | {"code": "changed-category-code"}, 422)
    message = post(owner, edit, fields | {"parent_id": child}, 422)
    assert "親子関係が循環" in message
    assert "子分野" in post(owner, base + "/delete/" + root, fields, 409)
    post(owner, edit, fields, 303)
    post(owner, edit, fields | {"name": "別の名前"}, 409)
    assert sql(container, f"SELECT code,icon_key FROM categories WHERE id={root}").strip() == code + "\tit"

    assert anonymous.goto(origin + "/").ok
    expect(anonymous.locator(f'a[href="/categories/{code}"] [data-category-icon=it]')).to_be_visible()
    anonymous.set_viewport_size({"width": 390, "height": 900})
    assert_no_overflow(anonymous)
    screenshot(anonymous, "public-390")
    assert anonymous.goto(origin + "/categories/" + code).ok
    expect(anonymous.get_by_role("heading", name=name)).to_be_visible()
    assert anonymous.goto(origin + "/categories/" + child_code).status == 404

    linked = sql(container, "SELECT id FROM categories WHERE code='sample-ai'").strip()
    assert owner.goto(base + "/edit/" + linked).ok
    fields = form(owner) | {"reason": "correction", "current": password}
    assert "関連資格" in post(owner, base + "/delete/" + linked, fields, 409)
    assert owner.goto(base + "?q=sample-ai").ok
    expect(owner.locator("main article")).to_contain_text("関連資格数")
    count = sql(container, f"SELECT COUNT(*) FROM certification_categories WHERE category_id={linked}").strip()
    expect(owner.locator("main article dd").last).to_have_text(f"{count}件")

    assert owner.goto(base + "/delete/" + child).ok
    fields = form(owner) | {"reason": "correction", "current": password}
    post(owner, base + "/delete/" + child, fields, 303)
    assert owner.goto(edit).ok
    fields = form(owner) | {"reason": "correction", "current": password, "status": "SUSPENDED", "icon_key": "default"}
    post(owner, edit, fields, 303)
    assert anonymous.goto(origin + "/categories/" + code).status == 404
    assert sql(container, f"SELECT status,icon_key FROM categories WHERE id={root}").strip() == "SUSPENDED\tNULL"
    assert owner.goto(base + "/delete/" + root).ok
    fields = form(owner) | {"reason": "correction", "current": password}
    post(owner, base + "/delete/" + root, fields, 303)
    assert sql(container, f"SELECT COUNT(*) FROM categories WHERE id IN ({root},{child})").strip() == "0"
    audit = sql(container, "SELECT action, result, JSON_UNQUOTE(JSON_EXTRACT(details,'$.code')) "
                           "FROM admin_audit_logs WHERE action LIKE 'catalog-category-%'")
    assert f"catalog-category-create\tOK\t{code}" in audit
    assert f"catalog-category-edit\tOK\t{code}" in audit
    assert f"catalog-category-delete\tOK\t{code}" in audit
    assert "catalog-category-edit\tDENIED" in audit and password not in audit
    owner.set_viewport_size({"width": 320, "height": 740})
    print("PASS IMP-ADM-003-A category permissions, forms, references, revision, icons and 390/1280 layouts")
