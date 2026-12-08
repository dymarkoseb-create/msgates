(function () {
  const API_URL = "/api/chat-message.php";
    const STORAGE_KEY = "msg_chat_session_id";
  const MAX_HISTORY_ITEMS = 12;

  let conversationHistory = [];

  function getSessionId() {
    let sessionId = localStorage.getItem(STORAGE_KEY);

    if (!sessionId) {
      sessionId = "msg_" + Date.now().toString(36) + "_" + Math.random().toString(36).slice(2, 10);
      localStorage.setItem(STORAGE_KEY, sessionId);
    }

    return sessionId;
  }

  const sessionId = getSessionId();

  function createChatWidget() {
    const root = document.createElement("div");
    root.id = "msg-chat-widget";
    root.innerHTML = `
      <button class="msg-chat-button" type="button" aria-label="Open MS Gates chat">
        Chat
      </button>

      <div class="msg-chat-panel" aria-hidden="true">
        <div class="msg-chat-header">
          <div>
            <strong>MS Gates Assistant</strong>
            <span>Ask about sliding & cantilever gates</span>
          </div>
          <button class="msg-chat-close" type="button" aria-label="Close chat">×</button>
        </div>

        <div class="msg-chat-messages">
          <div class="msg-chat-message msg-chat-message-bot">
            Hi, I can help with gate questions, pricing guidance, or common gate problems. What would you like to know?
          </div>
        </div>

        <div class="msg-chat-quick-actions">
          <button type="button" data-message="Can I put a letterbox in a sliding gate?">Letterbox?</button>
          <button type="button" data-message="Is aluminium better because it does not rust?">Aluminium?</button>
          <button type="button" data-message="How much is a 5 metre electric gate?">Price?</button>
          <button type="button" data-message="My gate does not close, what should I check?">Gate fault?</button>
        </div>

        <form class="msg-chat-form">
          <input
            class="msg-chat-input"
            type="text"
            placeholder="Type your question..."
            autocomplete="off"
            maxlength="1000"
          />
          <button class="msg-chat-send" type="submit">Send</button>
        </form>
      </div>
    `;

    document.body.appendChild(root);

    const openButton = root.querySelector(".msg-chat-button");
    const closeButton = root.querySelector(".msg-chat-close");
    const panel = root.querySelector(".msg-chat-panel");
    const messages = root.querySelector(".msg-chat-messages");
    const form = root.querySelector(".msg-chat-form");
    const input = root.querySelector(".msg-chat-input");
    const quickActions = root.querySelectorAll(".msg-chat-quick-actions button");

    function openChat() {
      root.classList.add("is-open");
      panel.setAttribute("aria-hidden", "false");
      input.focus();
    }

    function closeChat() {
      root.classList.remove("is-open");
      panel.setAttribute("aria-hidden", "true");
    }

    function addMessage(text, type) {
      const msg = document.createElement("div");
      msg.className = `msg-chat-message msg-chat-message-${type}`;
      msg.textContent = text;
      messages.appendChild(msg);
      messages.scrollTop = messages.scrollHeight;
    }

    function addNextQuestions(questions) {
      if (!Array.isArray(questions) || questions.length === 0) return;

      const wrap = document.createElement("div");
      wrap.className = "msg-chat-next-questions";

      questions.forEach((question) => {
        const btn = document.createElement("button");
        btn.type = "button";
        btn.textContent = question;
        btn.addEventListener("click", () => {
          sendMessage(question);
        });
        wrap.appendChild(btn);
      });

      messages.appendChild(wrap);
      messages.scrollTop = messages.scrollHeight;
    }

    async function sendMessage(text) {
      const message = String(text || "").trim();
      if (!message) return;

      addMessage(message, "user");
      input.value = "";
      conversationHistory.push({
      role: "user",
      content: message
     });

      const loading = document.createElement("div");
      loading.className = "msg-chat-message msg-chat-message-bot msg-chat-loading";
      loading.textContent = "Checking...";
      messages.appendChild(loading);
      messages.scrollTop = messages.scrollHeight;

      try {
        const response = await fetch(API_URL, {
          method: "POST",
          headers: {
            "Content-Type": "application/json"
          },
        body: JSON.stringify({
        sessionId,
        message,
        history: conversationHistory.slice(-MAX_HISTORY_ITEMS)
        })
     });

        const data = await response.json();

        loading.remove();

        if (!data.ok) {
          addMessage(data.message || "Sorry, something went wrong. Please try again.", "bot");
          return;
        }

        addMessage(data.answer || "I could not find a clear answer.", "bot");
        conversationHistory.push({
        role: "assistant",
        content: data.answer || "I could not find a clear answer."
        });

        conversationHistory = conversationHistory.slice(-MAX_HISTORY_ITEMS);

        if (data.nextQuestions) {
          addNextQuestions(data.nextQuestions);
        }
      } catch (error) {
        loading.remove();
        addMessage("Sorry, I could not connect to the chat service. Please try again.", "bot");
      }
    }

    openButton.addEventListener("click", openChat);
    closeButton.addEventListener("click", closeChat);

    form.addEventListener("submit", (event) => {
      event.preventDefault();
      sendMessage(input.value);
    });

    quickActions.forEach((button) => {
      button.addEventListener("click", () => {
        sendMessage(button.dataset.message);
      });
    });
  }

  if (document.readyState === "loading") {
    document.addEventListener("DOMContentLoaded", createChatWidget);
  } else {
    createChatWidget();
  }
})();