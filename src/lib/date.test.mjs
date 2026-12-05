import assert from "node:assert/strict";
import { readFile } from "node:fs/promises";
import { test } from "node:test";
import vm from "node:vm";
import ts from "typescript";

async function loadDateModule() {
  const source = await readFile(new URL("./date.ts", import.meta.url), "utf8");
  const { outputText } = ts.transpileModule(source, {
    compilerOptions: { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 },
  });
  const module = { exports: {} };
  vm.runInNewContext(outputText, { module, exports: module.exports }, { filename: "date.ts" });
  return module.exports;
}

test("formatWibDateTime normalizes naive UTC, ISO UTC, and +07:00 timestamps identically to WIB", async () => {
  const { formatWibDateTime, parseJakartaDateTime } = await loadDateModule();

  const expected = "4 Des 2026, 15.27 WIB";
  const inputs = [
    "2026-12-04 08:27:00",
    "2026-12-04T08:27:00",
    "2026-12-04T08:27:00.000000",
    "2026-12-04T08:27:00.000000Z",
    "2026-12-04T08:27:00Z",
    "2026-12-04T15:27:00+07:00",
    "2026-12-04T15:27:00+0700",
  ];

  for (const input of inputs) {
    assert.equal(formatWibDateTime(input), expected, `Failed formatting ${input}`);
    assert.equal(
      parseJakartaDateTime(input)?.toISOString(),
      "2026-12-04T08:27:00.000Z",
      `Failed UTC instant normalization for ${input}`,
    );
  }
});

test("parseJakartaDateTime keeps date-only values on Jakarta calendar day and never double-shifts zoned dates", async () => {
  const { formatWibDate, formatWibDateTime, parseJakartaInput, toJakartaDateTimeInput } = await loadDateModule();

  assert.equal(formatWibDate("2026-12-04"), "4 Desember 2026");
  assert.equal(formatWibDateTime("2026-12-04T15:27:00+07:00"), "4 Des 2026, 15.27 WIB");
  assert.equal(formatWibDateTime("2026-12-04T01:27:00-07:00"), "4 Des 2026, 15.27 WIB");
  assert.equal(toJakartaDateTimeInput("2026-12-04 08:27:00"), "2026-12-04T15:27");

  // Local Jakarta wall-clock picker values remain +07:00
  const localPicked = parseJakartaInput("2026-12-06T18:00");
  assert.equal(localPicked?.toISOString(), "2026-12-06T11:00:00.000Z");
  assert.equal(formatWibDateTime(localPicked), "6 Des 2026, 18.00 WIB");
});
