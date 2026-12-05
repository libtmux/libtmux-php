import { pathToFileURL } from "node:url";

const source = pathToFileURL(process.argv[2]).href;
const { encodeWhereDocument, decodeWhereDocument } = await import(source + "/selection.ts");
const { compileWhere } = await import(source + "/_internal/selection/compile.ts");

interface Input {
  cases: Record<string, { document: unknown }>;
  rows: Record<string, string>[];
}

const { cases, rows }: Input = JSON.parse(await Bun.stdin.text());
const results: Record<string, unknown> = {};

for (const [name, input] of Object.entries(cases)) {
  try {
    const selection = decodeWhereDocument(input.document);
    const compiled = compileWhere(selection.model, selection.where);
    const matches = rows.map((scalars) =>
      compiled.matches({ model: selection.model, scalars }, () => undefined),
    );

    results[name] = {
      document: JSON.parse(encodeWhereDocument(selection)),
      matches,
    };
  } catch (error) {
    results[name] = { refusal: String(error) };
  }
}

process.stdout.write(JSON.stringify(results));
