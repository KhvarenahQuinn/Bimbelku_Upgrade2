import { expect, type Page } from "@playwright/test";

export const REAPPLY_TOKEN_STORAGE_KEY = "teacher_reapply_token";

/**
 * Halaman /login dipakai untuk memastikan tutor yang ditolak mendapat jalur
 * lamaran ulang, bukan jalan buntu.
 */
export class LoginPage {
  constructor(private readonly page: Page) {}

  async goto(): Promise<void> {
    await this.page.goto("/login");
    // Vite dev memuat chunk rute secara lazy pada permintaan pertama, jadi
    // pemeriksaan pertama memakai batas waktu yang lebih longgar.
    await expect(this.page.getByRole("heading", { name: "Masuk ke BimbelKu" })).toBeVisible({ timeout: 45_000 });
  }

  async submitCredentials(email: string, password: string): Promise<void> {
    await this.page.getByLabel("Email", { exact: false }).fill(email);
    await this.page.getByLabel("Kata sandi", { exact: false }).first().fill(password);
    await this.page.getByRole("button", { name: /^Masuk$/ }).click();
  }

  reapplyPrompt() {
    return this.page.getByText("Akun tutor Anda ditolak, tetapi masih dapat diajukan ulang.");
  }

  reapplyLink() {
    return this.page.getByRole("link", { name: /Ajukan ulang verifikasi/ });
  }
}

/**
 * Halaman /guru/ajukan-ulang: verifikasi kata sandi (langkah 1), data + dokumen
 * (langkah 2), dan pengiriman dengan step-up password (langkah 3).
 */
export class TeacherReapplicationPage {
  constructor(private readonly page: Page) {}

  async goto(email?: string): Promise<void> {
    const suffix = email ? `?email=${encodeURIComponent(email)}` : "";
    await this.page.goto(`/guru/ajukan-ulang${suffix}`);
    await expect(this.page.getByRole("heading", { name: "Ajukan ulang verifikasi" })).toBeVisible({ timeout: 45_000 });
  }

  emailInput() {
    return this.page.locator("#reapply-email");
  }

  passwordInput() {
    return this.page.locator("#reapply-password");
  }

  async verifyPassword(password: string): Promise<void> {
    await this.passwordInput().fill(password);
    await this.page.getByRole("button", { name: /Verifikasi & lanjutkan/ }).click();
  }

  reasonPanel() {
    return this.page.getByText("Alasan penolakan admin").locator("..").locator("..");
  }

  identityList() {
    return this.page.getByText("Data identitas terkunci").locator("..");
  }

  blockedPanel() {
    return this.page.getByRole("status").filter({ hasText: "Belum dapat mengirim lamaran ulang" });
  }

  uploadInput(documentKey: "identity_document" | "live_selfie" | "qualification_document") {
    return this.page.locator(`#reapply-row-${documentKey.replaceAll("_", "-")} input[type="file"]`);
  }

  async upload(documentKey: "identity_document" | "live_selfie" | "qualification_document", file: { name: string; mimeType: string; buffer: Buffer }): Promise<void> {
    await this.uploadInput(documentKey).setInputFiles(file);
  }

  degreeInput() {
    return this.page.locator("#reapply-public-degree");
  }

  async goToReview(): Promise<void> {
    await this.page.getByRole("button", { name: /^Lanjutkan$/ }).click();
  }

  stepUpPasswordInput() {
    return this.page.locator("#reapply-submit-password");
  }

  confirmationCheckbox() {
    return this.page.getByRole("checkbox");
  }

  async submit(password: string): Promise<void> {
    await this.stepUpPasswordInput().fill(password);
    // Radix Checkbox adalah <button role="checkbox">, jadi diklik lalu status
    // aria-checked diverifikasi alih-alih memakai check() milik input native.
    await this.confirmationCheckbox().click();
    await expect(this.confirmationCheckbox()).toHaveAttribute("aria-checked", "true");
    await this.page.getByRole("button", { name: /Kirim lamaran ulang/ }).click();
  }

  /**
   * Kartu sukses, bukan toast: teks yang sama juga muncul pada notifikasi toast
   * sehingga locator dibatasi pada paragraf kartu agar tidak bentrok.
   */
  successCard(submission: number) {
    return this.page
      .getByRole("paragraph")
      .filter({ hasText: new RegExp(`^Lamaran ulang (ke-|#)${submission} terkirim\\.$`) });
  }

  async sessionToken(): Promise<string | null> {
    return this.page.evaluate((key) => sessionStorage.getItem(key), REAPPLY_TOKEN_STORAGE_KEY);
  }

  async localToken(): Promise<string | null> {
    return this.page.evaluate((key) => localStorage.getItem(key), REAPPLY_TOKEN_STORAGE_KEY);
  }
}

/** JPEG 1x1 valid; cukup untuk pemeriksaan getimagesizefromstring di server. */
export const MINIMAL_JPEG = Buffer.from(
  "/9j/4AAQSkZJRgABAQEAYABgAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AKp//2Q==",
  "base64",
);

/** PDF minimal dengan header %PDF- yang lolos pemeriksaan magic bytes. */
export const MINIMAL_PDF = Buffer.from(
  "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 0/Kids[]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n",
  "utf8",
);

/** PNG 1x1 valid sebagai alternatif berkas gambar. */
export const MINIMAL_PNG = Buffer.from(
  "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==",
  "base64",
);
