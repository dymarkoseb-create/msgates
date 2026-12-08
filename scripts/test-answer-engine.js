const fs = require("fs");
const path = require("path");

const projectRoot = "C:\\dev\\MSgatesWWW";

const faqPath = path.join(projectRoot, "data", "knowledge", "ms-gates-faq-en.json");
const rulesPath = path.join(projectRoot, "data", "knowledge", "ms-gates-rules.json");

const faq = JSON.parse(fs.readFileSync(faqPath, "utf8"));
const rulesFile = JSON.parse(fs.readFileSync(rulesPath, "utf8"));

const query = process.argv.slice(2).join(" ").trim();

if (!query) {
  console.log("Usage:");
  console.log('node scripts\\test-answer-engine.js "Can I put a letterbox in a sliding gate?"');
  process.exit(1);
}

function scoreItem(item, query) {
  const q = query.toLowerCase();

  const text = [
    item.question,
    item.answer,
    item.category_title,
    item.topic,
    ...(item.tags || [])
  ]
    .join(" ")
    .toLowerCase();

  const words = q
    .split(/\s+/)
    .map((w) => w.trim())
    .filter(Boolean);

  let score = 0;

  for (const word of words) {
    if (item.question.toLowerCase().includes(word)) score += 6;
    if (item.answer.toLowerCase().includes(word)) score += 3;
    if ((item.tags || []).join(" ").toLowerCase().includes(word)) score += 4;
    if (text.includes(word)) score += 1;
  }

  // bonus za dokładne frazy
  if (text.includes(q)) score += 20;

  return score;
}

function searchFaq(query, limit = 5) {
  return faq.items
    .map((item) => ({
      ...item,
      score: scoreItem(item, query)
    }))
    .filter((item) => item.score > 0)
    .sort((a, b) => b.score - a.score)
    .slice(0, limit);
}

function getRuleDetails(ruleIds) {
  const rules = rulesFile.core_rules || [];

  return ruleIds
    .map((ruleId) => rules.find((rule) => rule.id === ruleId))
    .filter(Boolean);
}

function decideRoute(bestItem, query) {
  const text = `${query} ${bestItem?.question || ""} ${bestItem?.answer || ""}`.toLowerCase();

  if (
    text.includes("price") ||
    text.includes("cost") ||
    text.includes("how much") ||
    text.includes("quote")
  ) {
    return {
      route: "calculator_or_quote",
      note: "Customer may need calculator or quote flow."
    };
  }

  if (
    text.includes("not working") ||
    text.includes("does not close") ||
    text.includes("does not open") ||
    text.includes("fault") ||
    text.includes("repair")
  ) {
    return {
      route: "service_support",
      note: "Customer may need troubleshooting or service flow."
    };
  }

  return {
    route: "rag_answer",
    note: "Answer from FAQ/RAG knowledge base."
  };
}

const results = searchFaq(query, 5);
const best = results[0];

console.log("==================================================");
console.log("CUSTOMER QUESTION");
console.log("==================================================");
console.log(query);
console.log("");

if (!best) {
  console.log("No matching FAQ found.");
  console.log("Recommended action: ask for more details or send to human review.");
  process.exit(0);
}

const route = decideRoute(best, query);
const ruleDetails = getRuleDetails(best.rules || []);

console.log("==================================================");
console.log("ROUTE");
console.log("==================================================");
console.log(route.route);
console.log(route.note);
console.log("");

if (route.route === "calculator_or_quote") {
  console.log("==================================================");
  console.log("CALCULATOR / QUOTE FLOW");
  console.log("==================================================");
  console.log("This is a price or quote question.");
  console.log("The assistant should not answer from a random FAQ item.");
  console.log("");
  console.log("Recommended next questions:");
  console.log("1. What clear opening width do you need?");
  console.log("2. What gate height would you like?");
  console.log("3. Do you want a manual or electric gate?");
  console.log("4. What style or level of privacy do you prefer?");
  console.log("5. Do you need delivery only or installation?");
  console.log("6. Do you need accessories such as remotes, keypad, intercom or safety devices?");
  console.log("");
  process.exit(0);
}
console.log("==================================================");
console.log("BEST FAQ MATCH");
console.log("==================================================");
console.log(`${best.id} | score: ${best.score}`);
console.log(`Category: ${best.category_title}`);
console.log(`Intent: ${best.intent}`);
console.log(`Rules: ${(best.rules || []).join(", ") || "-"}`);
console.log("");
console.log(`Q: ${best.question}`);
console.log("");
console.log(`A: ${best.answer}`);
console.log("");

if (ruleDetails.length > 0) {
  console.log("==================================================");
  console.log("APPLIED MS GATES RULES");
  console.log("==================================================");

  for (const rule of ruleDetails) {
    console.log(`${rule.id}: ${rule.name}`);
    console.log(rule.rule);
    console.log("");
  }
}

console.log("==================================================");
console.log("OTHER POSSIBLE MATCHES");
console.log("==================================================");

for (const item of results.slice(1)) {
  console.log(`${item.id} | score: ${item.score} | ${item.question}`);
}