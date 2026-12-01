import type { Locator, Page } from "@playwright/test";

export type FinanceTabId = "report" | "payments" | "refunds" | "payouts";

export const PERIOD_KPI_LABELS = [
  "Pembayaran diterima",
  "Pendapatan platform",
  "Refund selesai",
  "Pencairan tutor",
  "Hak tutor tersisa",
] as const;

export const REPORT_TABLE_HEADERS = [
  "Waktu",
  "Jenis & referensi",
  "Pengguna",
  "Referensi Xendit",
  "Keterangan & UUID",
  "Entri buku besar",
  "Nominal",
] as const;

export class AdminFinanceCenterPage {
  readonly main: Locator;
  readonly pageTitle: Locator;
  readonly periodSummarySection: Locator;
  readonly emailInput: Locator;
  readonly passwordInput: Locator;
  readonly adminLoginButton: Locator;
  readonly accountFilterSelect: Locator;
  readonly unappliedFilterWarning: Locator;
  readonly applyFiltersButton: Locator;
  readonly resetFiltersButton: Locator;
  readonly exportExcelButton: Locator;
  readonly viewPdfButton: Locator;
  readonly filteredSummaryBanner: Locator;
  readonly ledgerTable: Locator;
  readonly ledgerColumnHeaders: Locator;
  readonly pdfPreviewDialog: Locator;
  readonly closePreviewButton: Locator;
  readonly errorToasts: Locator;

  constructor(private readonly page: Page) {
    this.main = page.getByRole("main");
    this.pageTitle = this.main.getByText("Pusat keuangan", { exact: true });
    this.periodSummarySection = this.main
      .getByText("Ringkasan periode (semua akun)", { exact: true })
      .locator("..")
      .locator("..");
    this.emailInput = page.getByLabel("Email admin");
    this.passwordInput = page.getByLabel("Kata sandi", { exact: true });
    this.adminLoginButton = page.getByRole("button", { name: "Masuk ke dashboard admin" });
    this.accountFilterSelect = this.main.getByLabel("Akun buku besar");
    this.unappliedFilterWarning = this.main
      .getByRole("status")
      .filter({ hasText: "Perubahan filter belum diterapkan" });
    this.applyFiltersButton = this.main.getByRole("button", { name: "Terapkan" });
    this.resetFiltersButton = this.main.getByRole("button", { name: "Atur ulang" });
    this.exportExcelButton = this.main.getByRole("button", { name: "Ekspor Excel" });
    this.viewPdfButton = this.main.getByRole("button", { name: "Lihat PDF" });
    this.filteredSummaryBanner = this.main
      .getByText("Ringkasan hasil filter", { exact: true })
      .locator("..");
    this.ledgerTable = this.main.getByRole("table");
    this.ledgerColumnHeaders = this.ledgerTable.getByRole("columnheader");
    this.pdfPreviewDialog = page.getByRole("dialog", {
      name: /Pratinjau laporan-keuangan-bimbelku(?:-\d{8}-\d{6})?\.pdf/i,
    });
    this.closePreviewButton = page.getByRole("button", { name: "Tutup pratinjau" });
    this.errorToasts = page.locator('[data-sonner-toast][data-type="error"]');
  }

  async installQuickGuideDismissHandler(): Promise<void> {
    const closeTutorialButton = this.page.getByRole("button", { name: "Tutup tutorial" });
    await this.page.addLocatorHandler(closeTutorialButton, async () => {
      await closeTutorialButton.click();
    });
  }

  async gotoAdminLogin(): Promise<void> {
    await this.installQuickGuideDismissHandler();
    await this.page.goto("/admin/login");
  }

  async loginAsAdmin(email: string, password: string): Promise<void> {
    await this.emailInput.fill(email);
    await this.passwordInput.fill(password);
    await this.adminLoginButton.click();
    await this.page.waitForURL((url) => url.pathname === "/admin" || url.pathname.startsWith("/admin/finance"));
  }

  async gotoFinanceCenter(tab: FinanceTabId = "report"): Promise<void> {
    await this.page.goto(`/admin/finance?tab=${tab}`);
  }

  tabButton(label: "Laporan" | "Pembayaran" | "Refund" | "Pencairan"): Locator {
    return this.main.getByRole("button", { name: new RegExp(`^${label}\\b`) });
  }

  periodKpiCard(label: (typeof PERIOD_KPI_LABELS)[number]): Locator {
    return this.periodSummarySection.getByText(label, { exact: true }).locator("..");
  }

  async readPeriodKpiTexts(): Promise<Record<string, string>> {
    const result: Record<string, string> = {};
    for (const label of PERIOD_KPI_LABELS) {
      result[label] = (await this.periodKpiCard(label).innerText()).trim();
    }
    return result;
  }

  async availableAccountFilterValues(): Promise<string[]> {
    const options = this.accountFilterSelect.getByRole("option");
    const count = await options.count();
    const values: string[] = [];
    for (let i = 0; i < count; i++) {
      const value = await options.nth(i).getAttribute("value");
      if (value) values.push(value);
    }
    return values;
  }

  async selectAccountFilter(accountCode: string): Promise<void> {
    await this.accountFilterSelect.selectOption(accountCode);
  }

  async readHeaderTexts(): Promise<string[]> {
    const count = await this.ledgerColumnHeaders.count();
    const headers: string[] = [];
    for (let i = 0; i < count; i++) {
      headers.push(((await this.ledgerColumnHeaders.nth(i).textContent()) ?? "").trim());
    }
    return headers;
  }

  async mainContentText(): Promise<string> {
    return await this.main.innerText();
  }
}
