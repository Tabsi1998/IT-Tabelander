import AxeBuilder from "@axe-core/playwright";
import { adminState, mockAdmin } from "./admin-fixtures.js";
import { expect, expectNoSidewaysScroll, mockApi, test } from "./fixtures.js";

// The cost estimator "Was kostet meine Website?" (#200).

async function expectAccessible(page) {
  const result = await new AxeBuilder({ page }).withTags(["wcag2a", "wcag2aa", "wcag21a", "wcag21aa"]).analyze();
  expect(result.violations.map((item) => `${item.id}: ${item.nodes.slice(0, 2).map((node) => node.target.join(" ")).join(" | ")}`)).toEqual([]);
}

test("switched off, the website shows no estimator and no menu entry (#200)", async ({ page }) => {
  await mockApi(page);
  await page.goto("/");
  await expect(page.getByRole("heading", { name: "Wie kann ich helfen?" })).toBeVisible();
  await page.waitForLoadState("networkidle");
  await expect(page.getByRole("heading", { name: "Was kostet meine Website?" })).toHaveCount(0);
  await expect(page.getByRole("link", { name: "Website-Kosten" })).toHaveCount(0);
});

test("the estimate follows the answers and says it is non-binding (#200)", async ({ page }) => {
  await mockApi(page, { estimator: true });
  await page.goto("/#website-kosten");
  const section = page.locator("#website-kosten");
  await expect(section.getByRole("heading", { name: "Was kostet meine Website?" })).toBeVisible();
  const result = section.getByRole("complementary", { name: "Deine Schätzung" });
  await expect(result).toContainText("500 € bis 900 €");
  await expect(result).toContainText("Unverbindliche Schätzung, kein Angebot");

  await section.getByRole("radio", { name: /Firmenwebsite/ }).check();
  await section.getByRole("slider", { name: "Wie viele Seiten?" }).fill("5");
  await section.getByRole("checkbox", { name: /Blog oder News/ }).check();
  await section.getByRole("radio", { name: /Updates und Sicherung/ }).check();
  // 1.200-2.500 + 4 pages x 80-150 + blog 200-500
  await expect(result).toContainText("1.720 € bis 3.600 €");
  await expect(result).toContainText("20 € bis 40 € im Monat");
  await expectAccessible(page);
  await expectNoSidewaysScroll(page);
});

test("an estimate becomes an inquiry with the answers, not the price (#200)", async ({ page }) => {
  const sent = await mockApi(page, { estimator: true });
  await page.goto("/#website-kosten");
  const section = page.locator("#website-kosten");
  await section.getByRole("radio", { name: /Online-Shop/ }).check();
  await section.getByRole("checkbox", { name: /Mehrsprachig/ }).check();
  await section.getByRole("button", { name: "Daraus eine Anfrage machen" }).click();
  await section.getByLabel("Name").fill("Maria Muster");
  await section.getByLabel("E-Mail").fill("maria@example.at");
  await section.getByRole("checkbox", { name: /Datenschutzerklärung/ }).check();
  await expectAccessible(page);
  await section.getByRole("button", { name: "Anfrage senden" }).click();
  await expect(section.getByRole("status")).toContainText("ANF-NEU12345");

  const inquiry = sent.find((item) => item.path === "/inquiries");
  expect(inquiry.body.request_type).toBe("website");
  expect(inquiry.body.website).toEqual({ kind: "shop", pages: 1, features: ["multilingual"], maintenance: "none" });
  expect(inquiry.body.description.length).toBeGreaterThanOrEqual(10);
  expect(inquiry.body).not.toHaveProperty("website_estimate");
});

test("admin: placeholders keep the estimator off until the prices are confirmed (#200)", async ({ page }) => {
  const state = adminState();
  await mockAdmin(page, state);
  await page.goto("/admin/website-kosten");
  await expect(page.getByRole("heading", { level: 1, name: "Website-Kosten" })).toBeVisible();
  await expect(page.getByText(/Platzhalter: Diese Preise sind Beispielwerte/)).toBeVisible();
  const toggle = page.getByRole("switch", { name: "Kosten-Schätzer auf der Website zeigen" });
  await expect(toggle).toBeDisabled();

  await page.getByLabel("Onepager: von €").fill("600");
  await page.getByRole("checkbox", { name: /Die Preise sind geprüft/ }).check();
  await toggle.click();
  await page.getByRole("button", { name: "Speichern" }).click();
  await expect(page.getByText("Der Kosten-Schätzer ist auf der Website zu sehen.")).toBeVisible();
  await expect(page.getByText(/Platzhalter: Diese Preise sind Beispielwerte/)).toHaveCount(0);
  const saved = state.sent.find((item) => item.path === "/admin/website-estimate").body;
  expect(saved).toMatchObject({ enabled: true, confirmed: true });
  expect(saved.kinds[0]).toMatchObject({ key: "onepager", min: 600, max: 900 });
});
