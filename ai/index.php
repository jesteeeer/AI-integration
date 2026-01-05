<?php
// chat.php
session_start();

// --------- Configuration (edit if needed) ----------
$OLLAMA_API_URL = 'http://127.0.0.1:11434/api/chat'; // Ollama chat endpoint
$MODEL = 'gemma3:270m'; // the model name installed in Ollama
// ---------------------------------------------------

header('Content-Type: text/html; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'send') {

    $userMsg = trim($_POST['message'] ?? '');
    if ($userMsg === '') {
        echo json_encode(['ok' => false, 'error' => 'Empty message']);
        exit;
    }

    // --- Basic topic filter (server-side restriction) ---
    $cosmeticKeywords = [
        'cosmetic','makeup','skincare','skin care','beauty','toner','moisturizer','foundation',
        'blush','lipstick','concealer','powder','serum','cleanser','sunscreen','spf',
        'primer','eyeshadow','mascara','fragrance','perfume','grooming','self care'
    ];

    $isCosmeticRelated = false;
    foreach ($cosmeticKeywords as $kw) {
        if (stripos($userMsg, $kw) !== false) {
            $isCosmeticRelated = true;
            break;
        }
    }

    if (!$isCosmeticRelated) {
        echo json_encode([
            'ok' => true,
            'reply' => "Sorry, I can only answer cosmetics-related questions."
        ]);
        exit;
    }
    // ----------------------------------------------------

    // ensure session messages array exists
    if (!isset($_SESSION['chat_messages']) || !is_array($_SESSION['chat_messages'])) {
        $_SESSION['chat_messages'] = [];
    }

    // append user message to session history
    $_SESSION['chat_messages'][] = ['role' => 'user', 'content' => $userMsg];

    // ---- Load makeup list file ----
    $makeupData = file_exists('makeup_list.txt')
        ? file_get_contents('makeup_list.txt')
        : "No makeup data file found.";

    // ---- System instruction using TXT content ----
    $systemPrompt = [
        "role" => "system",
        "content" =>
            "You are a cosmetics expert. You must ONLY answer based on the information 
             provided in the following makeup database. 
             If the user asks anything that is not found in this database, reply ONLY with:
             'Sorry, the information is not available in my makeup list.'

             ---- START OF MAKEUP LIST ----
             $makeupData
             ---- END OF MAKEUP LIST ----"
    ];

    // Merge system + chat history
    $allMessages = array_merge([$systemPrompt], $_SESSION['chat_messages']);

    $payload = [
        'model' => $MODEL,
        'messages' => $allMessages,
        'stream' => false
    ];

    $ch = curl_init($OLLAMA_API_URL);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Accept: application/json'
    ]);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_TIMEOUT, 60);

    $responseRaw = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpStatus = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($responseRaw === false || $curlErr) {
        echo json_encode(['ok' => false, 'error' => 'cURL error: ' . $curlErr]);
        exit;
    }

    if ($httpStatus >= 400) {
        echo json_encode(['ok' => false, 'error' => "Ollama returned HTTP $httpStatus", 'body' => $responseRaw]);
        exit;
    }

    $decoded = json_decode($responseRaw, true);
    $assistantText = null;

    if (isset($decoded['choices'][0]['message']['content'])) {
        $assistantText = $decoded['choices'][0]['message']['content'];
    } elseif (isset($decoded['response']['content'])) {
        $assistantText = $decoded['response']['content'];
    } elseif (isset($decoded['text'])) {
        $assistantText = $decoded['text'];
    } elseif (isset($decoded['choices'][0]['content'])) {
        $assistantText = $decoded['choices'][0]['content'];
    } elseif (isset($decoded['message']['content'])) {
        $assistantText = $decoded['message']['content'];
    }

    if ($assistantText === null) {
        echo json_encode(['ok' => false, 'error' => 'Unexpected Ollama response shape', 'body' => $decoded]);
        exit;
    }

    $_SESSION['chat_messages'][] = ['role' => 'assistant', 'content' => $assistantText];

    echo json_encode(['ok' => true, 'reply' => $assistantText]);
    exit;
}

// If GET request, render the chat UI
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<meta name="viewport" content="width=device-width,initial-scale=1" />
<title>Local Ollama Chat (gemma3:270m)</title>
<style>
  body{font-family:system-ui,-apple-system,Segoe UI,Roboto,"Helvetica Neue",Arial;margin:0;background:#f6f7fb}
  .container{max-width:800px;margin:30px auto;padding:20px;background:#fff;border-radius:12px;box-shadow:0 6px 24px rgba(0,0,0,.08)}
  h1{margin:0 0 10px;font-size:20px}
  .chat{height:60vh;overflow:auto;padding:12px;border:1px solid #e6e9ef;border-radius:8px;background:#fbfcff}
  .msg{margin-bottom:12px;display:flex}
  .msg.user{justify-content:flex-end}
  .bubble{max-width:70%;padding:10px 12px;border-radius:12px;background:#eef2ff}
  .msg.user .bubble{background:#dfeffd}
  .meta{font-size:12px;color:#6b7280;margin-bottom:6px}
  form{display:flex;gap:8px;margin-top:12px}
  input[type="text"]{flex:1;padding:10px;border-radius:8px;border:1px solid #d1d5db}
  button{padding:10px 14px;border-radius:8px;border:none;background:#2563eb;color:#fff}
  .small{font-size:13px;color:#374151;margin-top:8px}
</style>
</head>
<body>
  <div class="container">
    <h1>Local Ollama Chat — <small style="font-weight:600"><?=htmlspecialchars($MODEL)?></small></h1>
    <div class="small">Make sure Ollama is running and the model <strong><?=htmlspecialchars($MODEL)?></strong> is installed.</div>
    <div id="chat" class="chat" aria-live="polite">
      <?php
        if (!empty($_SESSION['chat_messages']) && is_array($_SESSION['chat_messages'])) {
            foreach ($_SESSION['chat_messages'] as $m) {
                $role = $m['role'] === 'user' ? 'user' : 'assistant';
                $cls = $role === 'user' ? 'msg user' : 'msg';
                $meta = $role === 'user' ? 'You' : 'Assistant';
                echo '<div class="'. $cls .'">';
                echo '<div>';
                echo '<div class="meta">'.htmlspecialchars($meta).'</div>';
                echo '<div class="bubble">'.nl2br(htmlspecialchars($m['content'])).'</div>';
                echo '</div>';
                echo '</div>';
            }
        } else {
            echo '<div class="msg"><div><div class="meta">Assistant</div><div class="bubble">Hello — ask me anything about cosmetics from the makeup list.</div></div></div>';
        }
      ?>
    </div>

    <form id="chatForm" onsubmit="return sendMessage();">
      <input id="message" type="text" placeholder="Type your message..." autocomplete="off" />
      <button type="submit">Send</button>
    </form>

    <div style="margin-top:10px;">
      <button id="clearBtn" style="background:#ef4444;border:none;color:#fff;padding:8px 10px;border-radius:8px">Clear conversation</button>
    </div>
  </div>

<script>
const chatEl = document.getElementById('chat');
const form = document.getElementById('chatForm');
const input = document.getElementById('message');
const clearBtn = document.getElementById('clearBtn');

function appendMessage(role, text) {
  const msgDiv = document.createElement('div');
  msgDiv.className = role === 'user' ? 'msg user' : 'msg';
  const inner = document.createElement('div');
  const meta = document.createElement('div');
  meta.className = 'meta';
  meta.textContent = role === 'user' ? 'You' : 'Assistant';
  const bubble = document.createElement('div');
  bubble.className = 'bubble';
  bubble.innerHTML = text.replace(/\n/g,'<br/>');
  inner.appendChild(meta);
  inner.appendChild(bubble);
  msgDiv.appendChild(inner);
  chatEl.appendChild(msgDiv);
  chatEl.scrollTop = chatEl.scrollHeight;
}

async function sendMessage() {
  const text = input.value.trim();
  if (!text) return false;
  appendMessage('user', escapeHtml(text));
  input.value = '';
  input.disabled = true;

  try {
    const formData = new FormData();
    formData.append('action', 'send');
    formData.append('message', text);

    const resp = await fetch(location.href, {
      method: 'POST',
      body: formData
    });

    const data = await resp.json();

    if (data.ok) {
      appendMessage('assistant', escapeHtml(data.reply));
    } else {
      appendMessage('assistant', '<em>Error:</em> ' + escapeHtml(String(data.error || JSON.stringify(data.body || data))));
    }
  } catch (err) {
    appendMessage('assistant', '<em>Network/error:</em> ' + escapeHtml(err.message || String(err)));
  } finally {
    input.disabled = false;
    input.focus();
  }
  return false;
}

clearBtn.onclick = async () => {
  if (!confirm('Clear the conversation?')) return;
  const fd = new FormData();
  fd.append('action','clear');
  await fetch(location.href, { method: 'POST', body: fd });
  location.reload();
};

function escapeHtml(str) {
  return String(str)
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;')
    .replaceAll("'", '&#039;');
}

input.addEventListener('keydown', (e) => {
  if (e.key === 'Enter' && !e.shiftKey) {
    e.preventDefault();
    sendMessage();
  }
});
</script>

<?php
// Handle clear action
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'clear') {
    $_SESSION['chat_messages'] = [];
    header('Location: ' . $_SERVER['REQUEST_URI']);
    exit;
}
?>
