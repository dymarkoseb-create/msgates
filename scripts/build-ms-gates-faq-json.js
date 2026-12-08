const fs = require("fs");
const path = require("path");

const projectRoot = "C:\\dev\\MSgatesWWW";

const inputPath = path.join(
  projectRoot,
  "data",
  "knowledge",
  "source",
  "ms-gates-faq-en.md"
);

const outputPath = path.join(
  projectRoot,
  "data",
  "knowledge",
  "ms-gates-faq-en.json"
);

function slugify(text) {
  return text
    .toLowerCase()
    .replace(/['’]/g, "")
    .replace(/[^a-z0-9]+/g, "_")
    .replace(/^_+|_+$/g, "")
    .slice(0, 80);
}
function inferIntent(category, question, answer) {
  const text = `${category} ${question} ${answer}`.toLowerCase();

  // 1. Najpierw bardzo konkretne tematy techniczne MS Gates
  if (
    text.includes("aluminium") ||
    text.includes("aluminum") ||
    text.includes("letterbox") ||
    text.includes("steel") ||
    text.includes("rigidity") ||
    text.includes("foundation") ||
    text.includes("counterbalance") ||
    text.includes("support profile") ||
    text.includes("carriage") ||
    text.includes("carriages") ||
    text.includes("roller")
  ) {
    return "technical_question";
  }

  // 2. Planning / council / formalności UK
  if (
    text.includes("planning permission") ||
    text.includes("council") ||
    text.includes("conservation area") ||
    text.includes("listed building") ||
    text.includes("public footpath") ||
    text.includes("public road")
  ) {
    return "planning_permission";
  }

  // 3. Problemy serwisowe / awarie
  if (
    text.includes("fault") ||
    text.includes("problem") ||
    text.includes("not work") ||
    text.includes("does not close") ||
    text.includes("does not open") ||
    text.includes("remote") ||
    text.includes("photocell") ||
    text.includes("photocells") ||
    text.includes("noise") ||
    text.includes("noisy") ||
    text.includes("repair") ||
    text.includes("service") ||
    text.includes("maintenance") ||
    text.includes("error code") ||
    text.includes("stops halfway")
  ) {
    return "service_problem";
  }

  // 4. Cena / quote
  if (
    text.includes("price") ||
    text.includes("cost") ||
    text.includes("quote") ||
    text.includes("how much") ||
    text.includes("cheaper") ||
    text.includes("expensive")
  ) {
    return "price_question";
  }

  // 5. Kalkulator / konfigurator
  if (
    text.includes("calculator") ||
    text.includes("configure") ||
    text.includes("configuration") ||
    text.includes("buy online") ||
    text.includes("place order")
  ) {
    return "calculator_help";
  }

  // 6. Doradztwo zakupowe
  if (
    text.includes("which") ||
    text.includes("better") ||
    text.includes("suitable") ||
    text.includes("should i choose") ||
    text.includes("is it worth") ||
    text.includes("best choice") ||
    text.includes("good choice")
  ) {
    return "buying_advice";
  }

  return "technical_question";
}

function inferTags(category, question, answer) {
  const text = `${category} ${question} ${answer}`.toLowerCase();
  const tags = new Set();

  const tagMap = [
    ["cantilever gate", ["cantilever"]],
    ["sliding gate", ["sliding"]],
    ["automatic gate", ["automatic", "automation", "motor"]],
    ["steel", ["steel"]],
    ["aluminium", ["aluminium", "aluminum"]],
    ["foundation", ["foundation", "concrete"]],
    ["carriages", ["carriage", "carriages", "roller"]],
    ["photocells", ["photocell", "photocells"]],
    ["safety", ["safety", "risk", "crushing", "edge"]],
    ["wind", ["wind", "storm"]],
    ["privacy", ["privacy", "solid gate"]],
    ["planning permission", ["planning permission", "council"]],
    ["service", ["service", "maintenance", "repair"]],
    ["remote control", ["remote"]],
    ["intercom", ["intercom"]],
    ["keypad", ["keypad", "code"]],
    ["letterbox", ["letterbox"]],
    ["price", ["price", "cost", "quote"]],
    ["wide entrance", ["wide entrance", "12 metres", "10 metres", "8 metres"]],
    ["dog", ["dog"]],
    ["children", ["children", "kids"]]
  ];

  for (const [tag, keywords] of tagMap) {
    if (keywords.some((keyword) => text.includes(keyword))) {
      tags.add(tag);
    }
  }

  return Array.from(tags);
}

function inferRules(question, answer) {
  const text = `${question} ${answer}`.toLowerCase();
  const rules = [];

  if (text.includes("aluminium") || text.includes("aluminum")) {
    rules.push("rule_001");
  }

  if (text.includes("galvanising") || text.includes("galvanizing")) {
    rules.push("rule_002");
  }

  if (text.includes("letterbox")) {
    rules.push("rule_003");
  }

  if (
    text.includes("very wide") ||
    text.includes("12 metres") ||
    text.includes("10 metres") ||
    text.includes("8 metres") ||
    text.includes("two shorter gates")
  ) {
    rules.push("rule_004");
  }

  if (
    text.includes("price") ||
    text.includes("cost") ||
    text.includes("quote")
  ) {
    rules.push("rule_005");
  }

  if (
    text.includes("photos") ||
    text.includes("measurements") ||
    text.includes("site details")
  ) {
    rules.push("rule_006");
  }

  return [...new Set(rules)];
}

function categorySlugFromHeading(heading) {
  return slugify(
    heading
      .replace(/^[A-Z]\.\s*/i, "")
      .replace(/^Stage\s+\d+\s+—\s+/i, "")
  );
}

function parseFaqMarkdown(markdown) {
  const lines = markdown.split(/\r?\n/);

  let currentCategory = "general";
  let currentCategoryTitle = "General";
  const items = [];

  let currentQuestion = null;
  let currentNumber = null;
  let currentAnswerLines = [];

  function flushCurrentQuestion() {
    if (!currentQuestion || !currentNumber) return;

    const answer = currentAnswerLines.join("\n").trim();

    if (!answer) {
      throw new Error(`Missing answer for question ${currentNumber}: ${currentQuestion}`);
    }

    const id = `faq_${String(currentNumber).padStart(4, "0")}`;

    items.push({
      id,
      category: currentCategory,
      category_title: currentCategoryTitle,
      topic: slugify(currentQuestion),
      question: currentQuestion.trim(),
      answer,
      tags: inferTags(currentCategoryTitle, currentQuestion, answer),
      intent: inferIntent(currentCategoryTitle, currentQuestion, answer),
      priority: currentNumber <= 1000 ? "medium" : "low",
      rules: inferRules(currentQuestion, answer)
    });
  }

  for (const line of lines) {
  const categoryMatch = line.match(/^(?:##\s*)?([A-Q]\.\s+.+)$/);
const questionMatch = line.match(/^(?:###\s*)?(\d+)\.\s+(.+)$/);

    if (categoryMatch && !questionMatch) {
      flushCurrentQuestion();

      currentQuestion = null;
      currentNumber = null;
      currentAnswerLines = [];

      currentCategoryTitle = categoryMatch[1].trim();
      currentCategory = categorySlugFromHeading(currentCategoryTitle);
      continue;
    }

    if (questionMatch) {
      flushCurrentQuestion();

      currentNumber = Number(questionMatch[1]);
      currentQuestion = questionMatch[2].trim();
      currentAnswerLines = [];
      continue;
    }

    if (currentQuestion) {
      currentAnswerLines.push(line);
    }
  }

  flushCurrentQuestion();

  return items;
}

function main() {
  if (!fs.existsSync(inputPath)) {
    console.error(`Input file not found: ${inputPath}`);
    process.exit(1);
  }

  const markdown = fs.readFileSync(inputPath, "utf8");
  const items = parseFaqMarkdown(markdown);

  const faqNumbers = items.map((item) => Number(item.id.replace("faq_", "")));
  const missing = [];

  for (let i = 1; i <= 1000; i++) {
    if (!faqNumbers.includes(i)) {
      missing.push(i);
    }
  }

  const result = {
    brand: "MS Gates",
    language: "en",
    version: "1.0",
    generated_at: new Date().toISOString(),
    total_items: items.length,
    items
  };

  fs.writeFileSync(outputPath, JSON.stringify(result, null, 2), "utf8");

  console.log(`Done.`);
  console.log(`Created: ${outputPath}`);
  console.log(`Total items: ${items.length}`);

  if (missing.length > 0) {
    console.warn(`Missing FAQ numbers: ${missing.join(", ")}`);
  }

  if (items.length !== 1000) {
    console.warn(`Warning: expected 1000 items, got ${items.length}`);
  }
}

main();