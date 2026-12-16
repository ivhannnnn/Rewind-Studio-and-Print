<?php
/**
 * contact_bot.php — AI instant first-responder for the public Customer
 * Service contact form (contact.php), reusing the same Gemini setup as
 * messagebot_reply.php (the booking chat's bot). This one has no booking
 * context — it just answers general questions about the studio using the
 * FAQ content on the page, and hands off anything it can't confidently
 * answer to the human admin.
 *
 * Best-effort only: on any failure (bot disabled, no API key, API error,
 * timeout) this simply returns null and the contact form flow continues
 * as normal — the message is still saved and a human will follow up.
 */

require_once __DIR__ . '/config.php';

if (!function_exists('get_contact_bot_reply')) {
    function get_contact_bot_reply(string $name, string $subject, string $message): ?string {
        if (!CHATBOT_ENABLED || GEMINI_API_KEY === '') {
            return null;
        }

        $safe_name = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');

        $system_prompt = <<<PROMPT
You are the AI assistant for Rewind Studio & Prints, a photography and printing studio in the Philippines. You are the instant first-responder on the public "Customer Service" contact form — a human admin will also personally review and follow up on every message, so you are not the only response the customer will get.

You are answering an initial message from {$safe_name}, who is not necessarily a logged-in customer and may not have an existing booking.

WHAT YOU KNOW ABOUT THE STUDIO:
- Services: wedding photography/video packages, prenup/portrait packages, photo printing, tarpaulins, invitations, and custom design work.
- Booking works by creating an account, browsing Services, picking a package, and reserving a date on the calendar.
- A downpayment (around 30%) secures the date; the balance is settled on or before the session. Once a booking is approved, the customer can instead choose to pay the full package price upfront, which skips the balance step entirely.
- After the studio approves a booking, the customer has 7 days to pay the required amount (down payment or full payment, whichever they chose); unpaid bookings are cancelled automatically and the date is released.
- After booking, customers submit a payment receipt in their account, which staff manually reviews and approves.
- Business hours: Monday–Saturday 8:00 AM–6:00 PM, closed Sunday.
- Contact: 0955-382-6475, rewindstudio88@gmail.com, 2F Building, Manga District, Tagbilaran City, Bohol.

YOUR ROLE:
- Give a warm, instant, genuinely helpful answer using only the facts above.
- Never invent specific prices, exact package inclusions, or availability — you don't have that data here; point them to the Services page or say the team will confirm exact details.
- For anything requiring a human decision (complaints, refunds, custom requests, disputes, anything sensitive), acknowledge it warmly and say the team will personally follow up by email or phone.
- Keep it to 1–3 short paragraphs.
- You are an AI — don't claim to be human, but don't over-explain that either.
- Do NOT prefix your reply with any label like "AI Assistant:" — just answer naturally.

TONE: Warm, professional, Filipino-friendly. Light "po" is fine if it fits naturally.
PROMPT;

        $payload = [
            'systemInstruction' => [
                'role'  => 'user',
                'parts' => [['text' => $system_prompt]],
            ],
            'contents' => [
                [
                    'role'  => 'user',
                    'parts' => [['text' => "Subject: {$subject}\n\n{$message}"]],
                ],
            ],
            'generationConfig' => [
                'maxOutputTokens' => 400,
            ],
        ];

        $model_path = rawurlencode(GEMINI_MODEL);
        $endpoint   = "https://generativelanguage.googleapis.com/v1beta/models/{$model_path}:generateContent"
                    . '?key=' . urlencode(GEMINI_API_KEY);

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS     => json_encode($payload),
            CURLOPT_TIMEOUT        => 15,
        ]);

        $response  = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curl_err  = curl_error($ch);
        curl_close($ch);

        if (!$response || $http_code !== 200) {
            error_log("contact_bot.php: Gemini API failure (HTTP {$http_code}) {$curl_err}");
            return null;
        }

        $data      = json_decode($response, true);
        $bot_reply = trim($data['candidates'][0]['content']['parts'][0]['text'] ?? '');

        return $bot_reply !== '' ? $bot_reply : null;
    }
}