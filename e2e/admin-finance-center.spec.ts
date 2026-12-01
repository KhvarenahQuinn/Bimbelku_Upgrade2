import { execFileSync } from "node:child_process";
import fs from "node:fs";
import os from "node:os";
import path from "node:path";
import { expect, test } from "@playwright/test";
import {
  AdminFinanceCenterPage,
  PERIOD_KPI_LABELS,
  REPORT_TABLE_HEADERS,
} from "./pages/admin-finance-center.page";

const MUTATING_FINANCE_PATH_RE = /\/api\/admin\/(verify-payment|refunds\/\d+\/(complete|reconcile|retry)|finance\/payouts\/\d+\/reconcile)/;

const FORBIDDEN_RAW_ENUM_RE = /\b(waiting_verification|partially_paid|refund_pending|bimbelku_balance|xendit_original|bank_transfer|tutor_share|tutor_exit|lapsed_session|customer_wallet_liability|booking_settled|tutor_payable|platform_revenue)\b/i;

const REFUND_GATEWAY_LABELS: Record<string, string> = {
  PENDING: "Menunggu Xendit",
  SUBMITTING: "Sedang dikirim ke Xendit",
  SUCCEEDED: "Berhasil",
  FAILED: "Gagal diproses",
  REJECTED: "Ditolak Xendit",
  CANCELLED: "Dibatalkan",
};

const PAYOUT_GATEWAY_LABELS: Record<string, string> = {
  ACCEPTED: "Sedang diproses",
  PENDING: "Sedang diproses",
  SUCCEEDED: "Berhasil",
  FAILED: "Gagal",
  REVERSED: "Dikembalikan bank",
};

function readEnvValue(content: string, key: string): string {
  const escaped = key.replace(/[.*+?^${}()|[\]\\]/g, "\\$&");
  const match = content.match(new RegExp(`^${escaped}=(.*)$`, "m"));
  if (!match) return "";
  return match[1].trim().replace(/^["']|["']$/g, "");
}

function resolveAdminCredentials(): { email: string; password: string } {
  let email = (process.env.E2E_ADMIN_EMAIL || "").trim();
  let password = process.env.E2E_ADMIN_PASSWORD || "";

  if (!email || !password) {
    const backendEnvPath = path.resolve(process.cwd(), "bimbelku-backend/.env");
    if (fs.existsSync(backendEnvPath)) {
      const envContent = fs.readFileSync(backendEnvPath, "utf8");
      if (!email) {
        email =
          readEnvValue(envContent, "PRIMARY_ADMIN_EMAIL") ||
          readEnvValue(envContent, "SEED_ADMIN_EMAIL");
      }
      if (!password) {
        password = readEnvValue(envContent, "SEED_ADMIN_PASSWORD");
      }
    }
  }

  if (!email || !password) {
    throw new Error(
      "Admin E2E credentials are missing. Set E2E_ADMIN_EMAIL/E2E_ADMIN_PASSWORD or configure SEED_ADMIN_* in bimbelku-backend/.env.",
    );
  }

  return { email, password };
}

function validateXlsxBinaryWithPhp(filePath: string): void {
  const phpScript = `
    $file = $argv[1];
    $zip = new ZipArchive;
    if ($zip->open($file) !== true) {
      fwrite(STDERR, "Failed to open XLSX archive\\n");
      exit(2);
    }
    $required = [
      "[Content_Types].xml",
      "_rels/.rels",
      "xl/workbook.xml",
      "xl/_rels/workbook.xml.rels",
      "xl/styles.xml",
      "xl/worksheets/sheet1.xml",
      "xl/worksheets/sheet2.xml",
    ];
    foreach ($required as $part) {
      if ($zip->locateName($part) === false) {
        fwrite(STDERR, "Missing OOXML part: $part\\n");
        exit(3);
      }
    }
    for ($i = 0; $i < $zip->numFiles; $i++) {
      $name = (string) $zip->getNameIndex($i);
      if (str_ends_with($name, ".xml") || str_ends_with($name, ".rels")) {
        $dom = new DOMDocument;
        if (!@$dom->loadXML((string) $zip->getFromIndex($i))) {
          fwrite(STDERR, "Invalid XML in $name\\n");
          exit(4);
        }
      }
    }
    $contentTypes = (string) $zip->getFromName("[Content_Types].xml");
    if (!str_contains($contentTypes, "application/vnd.openxmlformats-package.relationships+xml")) {
      fwrite(STDERR, "Invalid rels ContentType in [Content_Types].xml\\n");
      exit(5);
    }
    $styles = (string) $zip->getFromName("xl/styles.xml");
    if (str_contains($styles, "<numFmts") || !str_contains($styles, 'numFmtId="3"')) {
      fwrite(STDERR, "Unexpected numFmt configuration in xl/styles.xml\\n");
      exit(6);
    }
    foreach (["xl/worksheets/sheet1.xml", "xl/worksheets/sheet2.xml"] as $sheet) {
      $xml = (string) $zip->getFromName($sheet);
      if (str_contains($xml, "<pane") || str_contains($xml, "<autoFilter")) {
        fwrite(STDERR, "Disallowed pane or autoFilter in $sheet\\n");
        exit(7);
      }
    }
    $zip->close();
  `;
  execFileSync("php", ["-r", phpScript, filePath], { stdio: "pipe" });
}

test.describe("Admin Finance Center (Pusat keuangan) — Read-Only E2E", () => {
  test("Tab 1 (Laporan): KPIs, headers, ledger filter flow, Excel export, and PDF preview", async ({ page }) => {
    const { email, password } = resolveAdminCredentials();
    const financePage = new AdminFinanceCenterPage(page);
    const mutatingRequests: string[] = [];

    page.on("request", (req) => {
      if (req.method() !== "GET" && MUTATING_FINANCE_PATH_RE.test(req.url())) {
        mutatingRequests.push(`${req.method()} ${req.url()}`);
      }
    });

    await test.step("Authenticate as Primary Admin and open Pusat keuangan (Laporan)", async () => {
      await financePage.gotoAdminLogin();
      await financePage.loginAsAdmin(email, password);

      const initialReportPromise = page.waitForResponse(
        (res) =>
          res.url().includes("/api/admin/finance/report?") &&
          res.request().method() === "GET" &&
          res.status() === 200,
      );
      await financePage.gotoFinanceCenter("report");
      await initialReportPromise;

      await expect(financePage.pageTitle).toBeVisible();
      await expect(financePage.tabButton("Laporan")).toBeVisible();
    });

    const initialKpis = await test.step("Verify 5 unified KPIs and 7 table headers", async () => {
      for (const label of PERIOD_KPI_LABELS) {
        await expect(financePage.periodKpiCard(label)).toBeVisible();
      }
      await expect(financePage.ledgerColumnHeaders).toHaveText([...REPORT_TABLE_HEADERS]);
      return await financePage.readPeriodKpiTexts();
    });

    await test.step("Filter by ledger account, verify unapplied warning, filtered summary, stable KPIs, and reset", async () => {
      const accountOptions = await financePage.availableAccountFilterValues();
      expect(accountOptions.length).toBeGreaterThan(0);

      const preferredAccount = accountOptions.includes("customer_wallet_liability")
        ? "customer_wallet_liability"
        : accountOptions[0];

      await financePage.selectAccountFilter(preferredAccount);
      await expect(financePage.unappliedFilterWarning).toBeVisible();

      const filteredResponsePromise = page.waitForResponse(
        (res) =>
          res.url().includes("/api/admin/finance/report?") &&
          res.url().includes(`account_code=${encodeURIComponent(preferredAccount)}`) &&
          res.request().method() === "GET" &&
          res.status() === 200,
      );
      await financePage.applyFiltersButton.click();
      const filteredResponse = await filteredResponsePromise;
      const filteredPayload = (await filteredResponse.json()) as {
        filtered_summary?: { count: number; total_amount: number };
      };

      await expect(financePage.unappliedFilterWarning).toBeHidden();
      const expectedCount = new Intl.NumberFormat("id-ID").format(
        filteredPayload.filtered_summary?.count ?? 0,
      );
      await expect(financePage.filteredSummaryBanner).toContainText(`${expectedCount} jurnal`);
      await expect(financePage.filteredSummaryBanner).toContainText("Total nominal terfilter:");

      const afterFilterKpis = await financePage.readPeriodKpiTexts();
      expect(afterFilterKpis).toEqual(initialKpis);

      const resetResponsePromise = page.waitForResponse(
        (res) =>
          res.url().includes("/api/admin/finance/report?") &&
          !res.url().includes("account_code=") &&
          res.request().method() === "GET" &&
          res.status() === 200,
      );
      await financePage.resetFiltersButton.click();
      await resetResponsePromise;

      await expect(financePage.accountFilterSelect).toHaveValue("");
      await expect(financePage.unappliedFilterWarning).toBeHidden();
    });

    await test.step("Export Excel (.xlsx) and validate ZIP + OOXML structure", async () => {
      const downloadPromise = page.waitForEvent("download");
      const responsePromise = page.waitForResponse(
        (res) =>
          res.url().includes("/api/admin/finance/report/excel") &&
          res.request().method() === "GET",
      );

      await financePage.exportExcelButton.click();
      const [download, response] = await Promise.all([downloadPromise, responsePromise]);

      expect(response.status()).toBe(200);
      expect(response.headers()["content-type"]).toContain(
        "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet",
      );
      expect(download.suggestedFilename()).toMatch(/\.xlsx$/i);

      const tempDir = fs.mkdtempSync(path.join(os.tmpdir(), "bku-e2e-xlsx-"));
      const tempXlsx = path.join(tempDir, download.suggestedFilename());
      try {
        await download.saveAs(tempXlsx);
        const stat = fs.statSync(tempXlsx);
        expect(stat.size).toBeGreaterThan(0);

        const bytes = fs.readFileSync(tempXlsx);
        expect(bytes.subarray(0, 4)).toEqual(Buffer.from([0x50, 0x4b, 0x03, 0x04]));

        validateXlsxBinaryWithPhp(tempXlsx);
      } finally {
        fs.rmSync(tempDir, { recursive: true, force: true });
      }
    });

    await test.step("Preview PDF and verify %PDF signature without error toasts", async () => {
      const pdfResponsePromise = page.waitForResponse(
        (res) =>
          res.url().includes("/api/admin/finance/report.pdf") &&
          res.request().method() === "GET",
      );

      await financePage.viewPdfButton.click();
      const pdfResponse = await pdfResponsePromise;

      expect(pdfResponse.status()).toBe(200);
      expect(pdfResponse.headers()["content-type"]).toContain("application/pdf");
      const pdfBuffer = await pdfResponse.body();
      expect(pdfBuffer.subarray(0, 5).toString("ascii")).toBe("%PDF-");

      await expect(financePage.pdfPreviewDialog).toBeVisible();
      await expect(financePage.errorToasts).toHaveCount(0);

      await financePage.closePreviewButton.click();
      await expect(financePage.pdfPreviewDialog).toBeHidden();
    });

    expect(mutatingRequests).toEqual([]);
  });

  test("Tabs 2, 3, and 4 (Pembayaran, Refund, Pencairan): humanizer labels, dual-display Xendit badges, and safe modal open/cancel", async ({ page }) => {
    const { email, password } = resolveAdminCredentials();
    const financePage = new AdminFinanceCenterPage(page);
    const mutatingRequests: string[] = [];

    page.on("request", (req) => {
      if (req.method() !== "GET" && MUTATING_FINANCE_PATH_RE.test(req.url())) {
        mutatingRequests.push(`${req.method()} ${req.url()}`);
      }
    });

    await financePage.gotoAdminLogin();
    await financePage.loginAsAdmin(email, password);
    await financePage.gotoFinanceCenter("report");
    await expect(financePage.pageTitle).toBeVisible();

    await test.step("Tab 2 (Pembayaran): verify humanizer copy, clean labels, and open/cancel confirmation modals", async () => {
      const paymentsResPromise = page.waitForResponse(
        (res) =>
          res.url().includes("/api/admin/finance/payments") &&
          res.request().method() === "GET" &&
          res.status() === 200,
      );
      await financePage.tabButton("Pembayaran").click();
      await paymentsResPromise;

      for (const label of [
        "Menunggu pemeriksaan",
        "Diterima 30 hari",
        "Ditolak 30 hari",
        "Masuk antrean refund",
      ]) {
        await expect(financePage.main.getByText(label, { exact: true }).first()).toBeVisible();
      }

      const pendingText = await financePage.mainContentText();
      expect(pendingText).not.toMatch(/append-only/i);
      expect(pendingText).not.toMatch(FORBIDDEN_RAW_ENUM_RE);

      const rejectButton = financePage.main.getByRole("button", { name: "Tolak" }).first();
      if ((await rejectButton.count()) > 0 && (await rejectButton.isEnabled())) {
        await rejectButton.click();
        const rejectDialog = page.getByRole("dialog").filter({ hasText: "Tolak bukti pembayaran" });
        await expect(rejectDialog).toBeVisible();
        await rejectDialog.getByRole("button", { name: "Batal" }).click();
        await expect(rejectDialog).toBeHidden();
      }

      const acceptButton = financePage.main.getByRole("button", { name: "Terima" }).first();
      if ((await acceptButton.count()) > 0 && (await acceptButton.isEnabled())) {
        await acceptButton.click();
        const acceptDialog = page.getByRole("dialog").filter({ hasText: "Rekonsiliasi pembayaran" });
        await expect(acceptDialog).toBeVisible();
        await acceptDialog.getByRole("button", { name: "Batal" }).click();
        await expect(acceptDialog).toBeHidden();
      }

      await financePage.main.getByRole("button", { name: "Riwayat", exact: true }).click();
      const historyText = await financePage.mainContentText();
      expect(historyText).not.toMatch(/append-only/i);
      expect(historyText).not.toMatch(FORBIDDEN_RAW_ENUM_RE);
    });

    await test.step("Tab 3 (Refund): verify humanizer copy, dual-display Xendit statuses, and safe modal open/cancel", async () => {
      const refundsResPromise = page.waitForResponse(
        (res) =>
          res.url().includes("/api/admin/finance/refunds") &&
          res.request().method() === "GET" &&
          res.status() === 200,
      );
      await financePage.tabButton("Refund").click();
      const refundsRes = await refundsResPromise;
      const refundsData = (await refundsRes.json()) as {
        pending?: Array<{ destination_method?: string | null; gateway_status?: string | null }>;
        history?: Array<{ destination_method?: string | null; gateway_status?: string | null }>;
      };

      for (const label of [
        "Menunggu",
        "Gagal",
        "Transfer 30 hari",
        "Masuk saldo 30 hari",
        "Total Saldo BimbelKu murid",
        "Aturan nominal",
      ]) {
        await expect(financePage.main.getByText(label, { exact: true }).first()).toBeVisible();
      }

      const pendingText = await financePage.mainContentText();
      expect(pendingText).not.toMatch(/append-only/i);
      expect(pendingText).not.toMatch(FORBIDDEN_RAW_ENUM_RE);

      const checkRefundDualBadges = async (
        items: Array<{ destination_method?: string | null; gateway_status?: string | null }> | undefined,
      ) => {
        const xenditItems = (items || []).filter(
          (item) => item.destination_method === "xendit_original" && item.gateway_status,
        );
        for (const item of xenditItems.slice(0, 5)) {
          const code = String(item.gateway_status);
          const label = REFUND_GATEWAY_LABELS[code.toUpperCase()] || "Dalam proses";
          await expect(financePage.main.getByText(label, { exact: false }).first()).toBeVisible();
          await expect(financePage.main.getByText(code, { exact: true }).first()).toBeVisible();
        }
      };

      await checkRefundDualBadges(refundsData.pending);

      const processManualButton = financePage.main
        .getByRole("button", { name: "Proses refund manual" })
        .first();
      if ((await processManualButton.count()) > 0 && (await processManualButton.isEnabled())) {
        await processManualButton.click();
        const refundDialog = page.getByRole("dialog").filter({ hasText: "Selesaikan refund" });
        await expect(refundDialog).toBeVisible();
        await refundDialog.getByRole("button", { name: "Batal" }).click();
        await expect(refundDialog).toBeHidden();
      }

      await financePage.main.getByRole("button", { name: "Riwayat", exact: true }).click();
      await checkRefundDualBadges(refundsData.history);
      const historyText = await financePage.mainContentText();
      expect(historyText).not.toMatch(/append-only/i);
      expect(historyText).not.toMatch(FORBIDDEN_RAW_ENUM_RE);
    });

    await test.step("Tab 4 (Pencairan): verify humanizer copy and dual-display Xendit payout status badges", async () => {
      const payoutsResPromise = page.waitForResponse(
        (res) =>
          res.url().endsWith("/api/admin/finance") &&
          res.request().method() === "GET" &&
          res.status() === 200,
      );
      await financePage.tabButton("Pencairan").click();
      const payoutsRes = await payoutsResPromise;
      const payoutsData = (await payoutsRes.json()) as {
        pending?: Array<{ status: string; gatewayStatus?: string | null }>;
        history?: Array<{ status: string; gatewayStatus?: string | null }>;
      };

      await expect(financePage.main.getByText("Pencairan berjalan otomatis", { exact: true })).toBeVisible();
      for (const label of [
        "Saldo tutor tersedia",
        "Sedang dikirim",
        "Berhasil 7 hari",
        "Komisi platform",
      ]) {
        await expect(financePage.main.getByText(label, { exact: true }).first()).toBeVisible();
      }

      const checkPayoutDualBadges = async (
        items: Array<{ status: string; gatewayStatus?: string | null }> | undefined,
      ) => {
        const gatewayItems = (items || []).filter((item) => Boolean(item.gatewayStatus));
        for (const item of gatewayItems.slice(0, 5)) {
          const code = String(item.gatewayStatus);
          const expectedLabel =
            item.status || PAYOUT_GATEWAY_LABELS[code.toUpperCase()] || "Sedang diproses";
          await expect(financePage.main.getByText(expectedLabel, { exact: true }).first()).toBeVisible();
          await expect(financePage.main.getByText(code, { exact: true }).first()).toBeVisible();
        }
      };

      await checkPayoutDualBadges(payoutsData.pending);
      const processingText = await financePage.mainContentText();
      expect(processingText).not.toMatch(/append-only/i);
      expect(processingText).not.toMatch(FORBIDDEN_RAW_ENUM_RE);

      await financePage.main.getByRole("button", { name: "Riwayat", exact: true }).click();
      await checkPayoutDualBadges(payoutsData.history);
      const historyText = await financePage.mainContentText();
      expect(historyText).not.toMatch(/append-only/i);
      expect(historyText).not.toMatch(FORBIDDEN_RAW_ENUM_RE);
    });

    await expect(financePage.errorToasts).toHaveCount(0);
    expect(mutatingRequests).toEqual([]);
  });
});
