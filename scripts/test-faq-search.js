const fs = require("fs");
const path = require("path");

const faqPath = path.join(
  "C:",
  "dev",
  "MSgatesWWW",
  "data",
  "knowledge",
  "ms-gates-faq-en.json"
);

const faq = JSON.parse(fs.readFileSync(faqPath, "utf8"));

const query = process.argv.slice(2).join(" ").toLowerCase();

if (!query) {
  console.log("Usage:");
  console.log('node scripts\\test-faq-search.js "aluminium gate"');
  process.exit(1);
}

function scoreItem(item, query) {
  const text = [
    item.question,
    item.answer,
    item.category_title,
    item.topic,
    ...(item.tags || [])
  ]
    .join(" ")
    .toLowerCase();

  const words = query
    .split(/\s+/)
    .map((w) => w.trim())
    .filter(Boolean);

  let score = 0;

  for (const word of words) {
    if (item.question.toLowerCase().includes(word)) score += 5;
    if (item.answer.toLowerCase().includes(word)) score += 3;
    if ((item.tags || []).join(" ").toLowerCase().includes(word)) score += 4;
    if (text.includes(word)) score += 1;
  }

  return score;
}

const results = faq.items
  .map((item) => ({
    ...item,
    score: scoreItem(item, query)
  }))
  .filter((item) => item.score > 0)
  .sort((a, b) => b.score - a.score)
  .slice(0, 10);

console.log(`Query: ${query}`);
console.log(`Results: ${results.length}`);
console.log("");

for (const item of results) {
  console.log("--------------------------------------------------");
  console.log(`${item.id} | score: ${item.score}`);
  console.log(`Category: ${item.category_title}`);
  console.log(`Intent: ${item.intent}`);
  console.log(`Rules: ${(item.rules || []).join(", ") || "-"}`);
  console.log(`Q: ${item.question}`);
  console.log(`A: ${item.answer}`);
  console.log("");
}