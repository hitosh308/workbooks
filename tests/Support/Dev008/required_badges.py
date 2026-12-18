"""Check administrator required badges against the isolated application in Chromium."""

import os
from pathlib import Path

from playwright.sync_api import expect

from browser import sql


def check(control, visible=True):
    expect(control).to_be_attached()
    assert control.evaluate("""(control, visible) => {
        const badges = Array.from(control.labels).flatMap(label => [
            ...label.querySelectorAll('.admin-required-badge'),
            label.nextElementSibling,
        ]).filter(badge => badge?.matches('.admin-required-badge:not([hidden])'));
        if (!visible) return badges.length === 0;
        if (badges.length !== 1 || badges[0].textContent !== '必須') return false;
        const style = getComputedStyle(badges[0]);
        return style.backgroundColor === 'rgb(253, 232, 233)' && style.color === 'rgb(180, 35, 52)';
    }""", visible), control.get_attribute("name")


def verify(origin, container, owner, password, guest):
    cert, exam = sql(container, "SELECT c.id,e.id FROM certifications c JOIN exam_versions e "
                     "ON e.id=c.default_exam_version_id WHERE c.code='sample-ai'").strip().split("\t")
    base = f"/admin/catalog/{cert}/{exam}"
    original_viewport = owner.viewport_size
    screenshots = os.environ.get("IMP_ADM_004_SCREENSHOTS")

    def show(path):
        assert owner.goto(origin + path).ok, path

    def input_for(name):
        return owner.locator(f'main [name="{name}"]:not([type="hidden"])')

    def fields(*, required, optional):
        for name in required:
            check(input_for(name))
        for name in optional:
            check(input_for(name), visible=False)

    def layout(screen):
        for width in (320, 390, 768, 1280):
            owner.set_viewport_size({"width": width, "height": 900})
            assert owner.evaluate("document.documentElement.scrollWidth <= innerWidth"), (screen, width)
            badges = owner.locator("main .admin-required-badge:visible")
            assert badges.count() > 0
            base_size = badges.first.evaluate("badge => parseFloat(getComputedStyle(badge).fontSize)")
            owner.evaluate("document.documentElement.style.fontSize = '200%'")
            assert owner.evaluate("document.documentElement.scrollWidth <= innerWidth"), (screen, width, "200%")
            assert badges.first.evaluate("badge => parseFloat(getComputedStyle(badge).fontSize)") == 2 * base_size
            owner.evaluate("document.documentElement.style.removeProperty('font-size')")
            if screenshots and width in (390, 1280):
                owner.screenshot(path=Path(screenshots) / f"{screen}-{width}.png", full_page=True)

    assert guest.goto(origin + "/admin/login").ok
    check(guest.get_by_label("管理者ID", exact=True))
    check(guest.get_by_label("パスワード", exact=True))
    assert guest.goto(origin + "/certifications").ok
    expect(guest.locator(".admin-required-badge, script[src*='admin-required-badges']")).to_have_count(0)

    show("/admin/accounts")
    check(owner.locator('form[action$="/add"] [name="role"]'))
    expect(owner.locator('form[action$="/reset"] [name="role"]')).to_have_count(0)
    show("/admin/categories/create")
    fields(required=("code", "name", "sort_order", "status"), optional=("parent_id",))
    check(input_for("icon_key").first, visible=False)

    show("/admin/certifications/create")
    fields(required=("code", "name"), optional=("description", "organization", "official_url"))
    layout("certification-create")
    form = owner.locator("main form")
    input_for("code").fill("required-badge-fixture")
    input_for("name").fill(" ")
    form.get_by_role("button", name="下書きで登録").click()
    dialog = owner.get_by_role("dialog")
    for name in ("reason", "current"):
        check(dialog.locator(f'[name="{name}"]'))
    dialog.get_by_label("操作理由").select_option("correction")
    dialog.get_by_label("現在のパスワード").fill(password)
    with owner.expect_response(lambda response: response.request.method == "POST") as response:
        dialog.get_by_role("button", name="下書きで登録").click()
    assert response.value.status == 422
    expect(owner.get_by_role("alert")).to_contain_text("資格名")

    show(base + "/schedule?edit=1")
    fields(required=("code", "fields[kind]", "fields[official_url]", "fields[checked_on]"),
           optional=("fields[title]", "fields[exam_starts]", "fields[exam_ends]", "fields[apply_deadline]"))
    for kind, needed in (("FIXED", True), ("CBT", False), ("UNANNOUNCED", False), ("FIXED", True)):
        input_for("fields[kind]").select_option(kind)
        check(input_for("fields[exam_starts]"), needed)
        assert input_for("fields[exam_starts]").get_attribute("aria-required") == ("true" if needed else None)
        assert input_for("fields[exam_starts]").get_attribute("required") is None
    layout("schedule-fixed")

    show(base + "/metrics?edit=1")
    input_for("fields[difficulty_level]").fill("3")
    input_for("fields[difficulty_basis]").select_option("OFFICIAL")
    check(input_for("fields[difficulty_source_url]"))
    check(input_for("fields[difficulty_checked_on]"))
    check(input_for("fields[difficulty_conditions]"), visible=False)
    input_for("fields[difficulty_basis]").select_option("ESTIMATE")
    check(input_for("fields[difficulty_source_url]"), visible=False)
    check(input_for("fields[difficulty_conditions]"))
    input_for("fields[study_hours_max]").fill("40")
    check(input_for("fields[study_hours_min]"))
    input_for("fields[pass_rate_pct]").fill("0")
    check(input_for("fields[pass_exam_year]"))
    input_for("fields[pass_conditions]").fill("春試験")
    check(input_for("fields[pass_exam_session]"))
    input_for("fields[pass_conditions]").fill("年度集計")
    check(input_for("fields[pass_exam_session]"), visible=False)

    show(base + "/materials?edit=1")
    # The open-by-code form uses the same field name as the editor.
    check(owner.locator('#catalog-editor [name="code"]'))
    fields(required=("fields[material_type]", "fields[title]"),
           optional=("fields[canonical_url]", "fields[checked_on]", "fields[image_code]"))
    input_for("fields[material_type]").select_option("REFERENCE")
    owner.get_by_text("アフィリエイト販売先を追加・変更", exact=True).click()
    check(input_for("offer[provider]"), visible=False)
    input_for("offer_enabled").check()
    check(input_for("offer[provider]"))
    input_for("offer[provider]").fill("other")
    check(input_for("offer[affiliate_url]"))
    input_for("offer[provider]").fill("rakuten")
    check(input_for("offer[affiliate_url]"), visible=False)
    input_for("offer[id]").fill("1")
    check(input_for("offer[previous_url]"))
    input_for("offer_enabled").uncheck()
    check(input_for("offer[previous_url]"), visible=False)

    show(base + "/images?edit=1")
    fields(required=("image", "alt_text", "rights_notes", "rights_confirmed"), optional=())
    show("/admin/imports")
    fields(required=("file",), optional=())
    for path in ("/admin/catalog/imports", "/admin/catalog/integrated-imports"):
        show(path)
        expect(owner.locator("fieldset legend .admin-required-badge:visible")).to_have_count(1)
        fields(required=(), optional=("catalog_file", "catalog_json"))

    owner.set_viewport_size(original_viewport)
    print("PASS IMP-ADM-004 badges, conditions, existing error, 4 viewport widths, 200% text, public isolation")
