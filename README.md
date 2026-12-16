# Personal Bridge

[العربية](#arabic) · [English](#english) · [Manual installation](MANUAL.md)

<a id="arabic"></a>

## العربية

ابعت رسالة من واتساب لرقم مخصص للجسر، وهيوصلك رد بوت تيليجرام أو Slack في نفس المحادثة. كل نسخة لها مالك واحد. لو عايز الجسر يفضل شغّال حتى وجهازك مقفول، ثبّته على سيرفر.

### قبل ما تبدأ

- جهّز **رقمين واتساب مختلفين**. رقمك اليومي لإرسال الرسائل، ورقم مخصص للجسر لمسح رمز QR. الربط عن طريق Baileys غير رسمي، وممكن يعرّض الرقم المربوط للإيقاف.
- **لو اخترت تيليجرام** افتح [حساب تيليجرام](https://my.telegram.org) واختار **API development tools**. أنشئ تطبيق لو معندكش واحد وجهّز **API ID** و**API hash**. دول مختلفين عن توكن البوت. احتفظ بيهم لنفسك.
- للسيرفر، اختار سيرفر Linux عليه Docker وDocker Compose v2 حديث، ومعاه Bash وcurl وtar. لو بتختار سيرفر جديد، صورة جاهزة فيها Docker هتوفر عليك خطوات التثبيت.
- اربط دومين فرعي زي `bridge.example.org` بعنوان السيرفر عن طريق سجل DNS من نوع A. لازم المنفذين 80 و443 يكونوا متاحين للجسر. لو السيرفر عليه مواقع بتستخدمهم بالفعل، استخدم سيرفر منفصل أو اختار التشغيل المحلي مع وكيل عكسي من إعدادك.

### تثبيت وتشغيل السيرفر بأمر واحد

افتح Terminal من لوحة السيرفر أو اتصل عن طريق SSH، والصق السطر ده في Bash. الأمر بينزّل [برنامج التثبيت](install.sh) من الريبو ده ويشغّله.

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/abdomo77/wa-tg-bridge-personal/personal/install.sh)
```

1. عند **Domain** اكتب الدومين فقط من غير `https://` أو مسار. أول تشغيل ممكن ياخد عدة دقائق.
2. اكتب إيميل الدخول واختر كلمة مرور من 12 حرف على الأقل، وكررها. الكتابة مش هتظهر أثناء إدخال كلمة المرور أو الـAPI hash.
3. عند **Destination** اختار **1** لو عايز Slack بس، أو **0** لو عايز تيليجرام مع إمكانية ربط Slack. الاختيار **0** بيطلب **API ID** ثم **API hash** لتيليجرام. البرنامج بيجهّز المفاتيح وقاعدة البيانات تلقائيًا.
4. افتح الرابط اللي هيظهر لك. لو شهادة HTTPS لسه بتتجهز، استنى شوية. ما تتخطّاش تحذير الشهادة. بعد التشغيل تقدر تقفل SSH والجسر هيفضل شغّال.

### ربط الحسابات

1. سجّل الدخول وافتح **الإعدادات**. من واتساب على هاتف الجسر اختار **الأجهزة المرتبطة ← ربط جهاز** وامسح الرمز.
2. من **نظرة عامة** كمّل الإعداد. اكتب رقمك اليومي بكود الدولة وابعت رسالة التحقق من الرقم ده لرقم الجسر.
3. اختار Slack أو تيليجرام. لربط Slack اتبع الخطوات تحت. لتيليجرام استخدم الرمز أو رقم الهاتف. اكتب اسم مستخدم البوت، اختبر الاتصال وفعّل الجسر.
4. جرّب تبعت رسالة من رقمك اليومي لرقم الجسر. لو الرد موصلش، راجع سجل الرسائل.

### ربط Slack بحسابك

بعد ربط البوت وقبل الاختبار، افتح الشات المطلوب في Slack وابدأ رد جوه الشات بمنشن حقيقي للبوت من حسابك المرتبط. الجسر بيحفظ الشات وبيعمل منشن للبوت في كل رسالة وملف. لتغيير الشات كرّر الخطوة في الشات الجديد. من غير اختيار، الإرسال بيكون في الـDM الرئيسي. لتثبيت شات له الأولوية، اضبط `SLACK_THREAD_PIN_CHANNEL_ID` على معرّف الـDM و`SLACK_THREAD_PIN_TS` على توقيت الرسالة الأصلية بصيغة `1234567890.123456` وأعد تشغيل الخدمات.

محتاج رابط HTTPS عام لاستقبال الردود. لو اخترت **Slack only** مش محتاج أي حساب تيليجرام.

1. من **الاتصالات ← Slack** افتح [تطبيقات Slack](https://api.slack.com/apps) واختار **Create New App → From a manifest**. اختار مساحة عملك وانسخ [ملف الإعداد](backend/public/slack-manifest.json) بصيغة JSON.
2. راجع الصلاحيات وثبّت التطبيق من حسابك أنت. التطبيق يقدر يقرأ رسائل خاصة ويرسل رسائل وملفات باسمك. استخدم تطبيق خاص بالنسخة دي وما تشاركش مفاتيحه.
3. من **OAuth & Permissions** انسخ **User OAuth Token** اللي بيبدأ بـ `xoxp-`، ومن **Basic Information** انسخ **Signing Secret**. أدخلهم في لوحة الجسر واضغط **ربط Slack**. اتأكد إن الاسم ومساحة العمل صح. بيانات الربط بتتحفظ مشفّرة في قاعدة بيانات النسخة.
4. في إعدادات تطبيق Slack فعّل **Event Subscriptions**. انسخ رابط الاستقبال من الجسر إلى **Request URL** وانتظر **Verified**. تحت **Subscribe to events on behalf of users** ضيف `message.im` واحفظ. لو اتطلب منك أعد تثبيت التطبيق بنفس الحساب.
5. في الجسر اختار **أكمل الإعداد** واكتب اسم البوت أو معرّف العضو، واختبره وفعّل التحويل. الاختبار بيبعت `@bot Hi` من حسابك. ردود البوت في المحادثة الخاصة دي ممكن توصل واتساب حتى لو بدأت الكلام من Slack.
6. لتغيير مسار شغّال اختار الوجهة الجديدة واضغط **تغيير الوجهة** ثم اختبر وفعّل. لفصل حسابك اضغط **فصل Slack** وألغِ صلاحيات التطبيق من Slack. لو بدأت بـ Slack بس، تقدر تضيف تيليجرام لاحقًا بأمر `bash start.sh --telegram` من مجلد المشروع.

### الإرسال كأنه من تطبيق Slack (اختياري)

الرسايل اللي بتتبعت بتوكن `xoxp-` بيتكتب عليها إنها جاية من app، وفيه AI agents مش بتستقبلها أو مش بترد عليها. لو البوت بيرد عليك لما تكلمه من Slack بنفسك بس مش بيرد على رسايل الجسر، فعّل الخطوة دي. الجسر هيبعت الرسايل والملفات بنفس الـ session اللي تطبيق Slack بيستخدمها، وباقي الطلبات بتفضل بالـ `xoxp-`.

1. افتح `https://app.slack.com` في Chrome **بنفس حساب Slack اللي ربطته** وافتح الـ workspace.
2. **الـ token:** افتح DevTools ← Console وشغّل السطر ده، وانسخ النتيجة اللي بتبدأ بـ `xoxc-`:
   ```js
   JSON.parse(localStorage.localConfig_v2).teams[location.pathname.split('/')[2]].token
   ```
3. **الـ cookies:** محتاج `d` و`dbd` مع بعض. من DevTools ← **Network** اكتب `api` في الفلتر واضغط أي محادثة. اعمل right‑click على أي طلب لـ `/api/...` ← **Copy** ← **Copy as cURL**. من جزء الـ cookie (`-b '...'`) خد `d=xoxd-...` و`dbd=v1-...`. ممكن كمان تلصق الـ cookie كله والجسر هياخد الاتنين دول بس.
4. في لوحة الجسر افتح **الاتصالات ← Slack ← الإرسال كأنه من تطبيق Slack**، الصق الـ token والـ cookies واضغط **حفظ الـ session**. الجسر بيتأكد إنها شغّالة وإنها لنفس الحساب.

> القيم دي بتدّي صلاحية كاملة على حسابك، فمتشاركهاش. الـ session بتتلغي لو عملت **Sign out** من المتصفح ده أو غيّرت الباسورد، وساعتها الإرسال هيفشل بـ `invalid_auth`. كرّر الخطوات 2–4 واضغط **تغيير الـ session**. ده API داخلي في Slack ومش مدعوم رسميًا.

### ربط Signal بحسابك

تقدر تخلّي رسايلك توصل لأي رقم أو username على **Signal**، زي AI agent، **من حساب Signal بتاعك إنت**. الرد بيرجعلك على واتساب. مش محتاج أي مفاتيح أو إعداد وقت التثبيت.

1. من **نظرة عامة ← أكمل الإعداد** اختار **Signal**، ووافق واضغط **اعرض الـ QR**.
2. على موبايلك افتح Signal ← **Settings ← Linked devices ← Link new device** وامسح الكود. حسابك بيفضل شغّال على موبايلك عادي.
3. اكتب رقم الجهة بكود الدولة (`+20…`) أو الـ username بتاعها (`name.01`)، واختبر وفعّل. الجسر بيبعت `Hi` من حسابك، وأي رد خلال دقيقتين بيأكد التوصيل.

- الجهة بتتحوّل وقت الربط لمعرّف ثابت (ACI). الجسر مش بيقرا غير رسايلها المباشرة، وبيرمي رسايل الصحاب والجروبات واللي بتكتبه من موبايلك قبل ما تتحفظ. النص والصور والفيديو والصوت والملفات والـ quote والـ reactions بتتنقل في الاتجاهين.
- signal-cli شغّال جوّه نفس الكونتينر على `127.0.0.1` بس، لأن الـ API بتاعه **ملوش أي authentication**. ما تفتحش البورت `8091` لبره. مفاتيح حسابك محفوظة في وحدة التخزين تحت `/state/signal`، فاحميها زي الباسورد.
- signal-cli بينزّل مرفقات كل الرسايل اللي بتوصل لحسابك، والجسر بيمسح أي مرفق عدّى عليه 72 ساعة.
- **Signal متاح على السيرفرات والأجهزة اللي معالجها x86-64 (Intel/AMD) بس.** signal-cli معندوش نسخة Linux لمعالجات ARM (زي Mac بـ Apple Silicon وسيرفرات ARM)، فالاختيار بيستخبى هناك. لإخفائه في أي مكان، ضيف سطر `BRIDGE_SIGNAL_ENABLED=false` في ملف `.bridge.env` في مجلد المشروع وشغّل أمر التشغيل تاني.
- Signal بيشيل الأجهزة المربوطة لو الموبايل مفتحش Signal حوالي 30 يوم. لو الجهاز اتشال، التحويل بيقف وبيوصلك تنبيه على واتساب تربطه تاني. **فك ربط Signal** من **الاتصالات** بيمسح المفاتيح، وبعدها شيل الجهاز من Linked devices على موبايلك.
- Signal بيقفل إصدارات signal-cli القديمة بعد كام شهر. إصدار signal-cli محدد في `runtime/Dockerfile`، وتشغيل أمر التثبيت تاني **مش** بينزّل نسخة جديدة من الجسر. عشان تحدّث، نزّل آخر نسخة من المشروع مكان المجلد القديم (من غير ما تمسح وحدة التخزين)، وقف الجسر، وشغّل أمر التشغيل تاني عشان الصورة تتبني من جديد.

### على جهازك بدل السيرفر

ثبّت وافتح [Docker Desktop](https://www.docker.com/products/docker-desktop/)، ونزّل [ملف ZIP](https://github.com/abdomo77/wa-tg-bridge-personal/archive/refs/heads/personal.zip) وفك الضغط. على Windows افتح `Start.cmd`، وعلى Mac افتح `Start.command` أو شغّل `bash start.sh` في المجلد. على Linux شغّل `bash start.sh`. لو اتسألت عن الدومين اضغط Enter من غير كتابة. افتح [لوحة التحكم المحلية](http://127.0.0.1:8000). لازم جهازك وDocker يفضلوا شغالين.

### التشغيل والخصوصية

- لإعادة التشغيل استخدم نفس أمر التثبيت أو نفس ملف التشغيل. الإعدادات والحساب محفوظين في وحدة تخزين Docker. التثبيت المنفصل القديم مش بيتنقل تلقائيًا.
- لإيقاف الجسر، افتح مجلد المشروع (على السيرفر `~/personal-bridge`) وشغّل `docker compose --env-file .bridge.env stop`. ما تمسحش وحدة التخزين لأنها فيها المفاتيح وقاعدة البيانات والجلسات.
- لو كتبت بيانات تطبيق تيليجرام غلط، شغّل `bash start.sh --telegram` من مجلد المشروع لإدخالها تاني.
- لو الرابط مش بيفتح، راجع الدومين وسجلات DNS والمنافذ، ثم شغّل `docker compose --env-file .bridge.env logs --tail 50` من نفس المجلد. ما تشاركش السجلات أو رموز الدخول أو ملفات الإعدادات.
- الجسر بيعالج الرسائل والمرفقات وبيبعتها للوجهة اللي اخترتها. حفظ نص الرسائل مقفول افتراضيًا، لكن بيانات التسليم والملفات المؤقتة والجلسات ممكن تفضل موجودة. افصل الأجهزة المرتبطة من واتساب وتيليجرام قبل ما تتخلص من السيرفر.

---

<a id="english"></a>

## English

Message a dedicated WhatsApp number and receive a reply from your Telegram or Slack bot in the same chat. Each installation has one owner. Run it on a server to keep forwarding messages while your computer is off.

### What you need

- **Two different WhatsApp numbers.** Send messages from your everyday number. Use a dedicated bridge phone to scan the QR code. Baileys is an unofficial WhatsApp client and the linked number may be suspended.
- **Only for Telegram**, a Telegram account and a bot to talk to. Sign in at [my.telegram.org](https://my.telegram.org), select **API development tools** and create an application if needed. Save the **API ID** and **API hash** privately. These are separate from a bot token.
- A Linux server with Docker, a recent Compose v2 or later, Bash, curl and tar. A server image with Docker preinstalled is the easiest starting point.
- A subdomain such as `bridge.example.org` with a DNS A record pointing to the server. Allow incoming TCP ports 80 and 443 and make sure they are free. If another site already uses them, use a separate server or manage your own reverse proxy in local mode.

### Install and start on a server

Open your server’s terminal or connect over SSH and paste this line in Bash. It downloads and runs the [installer](install.sh) from this repository.

```bash
bash <(curl -fsSL https://raw.githubusercontent.com/abdomo77/wa-tg-bridge-personal/personal/install.sh)
```

1. Enter the **domain** without `https://` or a path. The first build can take several minutes.
2. Enter your login email and a password of at least 12 characters. Confirm it. Password and hash input stays hidden.
3. At **Destination**, choose **1** for Slack only or **0** for Telegram with optional Slack. Only option **0** asks for your Telegram **API ID** and **API hash**. The installer generates the local keys and creates the SQLite database.
4. Visit the printed URL. HTTPS certificate issuance can take a few minutes. Wait for a valid certificate before signing in. You can disconnect SSH once the bridge starts. Docker restarts the service after a reboot unless you stopped it.

### Pair your phones and Telegram

1. Sign in and open **Settings**. On the dedicated WhatsApp phone, select **Linked devices → Link a device** and scan the QR code.
2. Choose **Overview → Finish setup**. Enter your everyday number with its country code. Send the verification message from that number to the bridge number.
3. Choose Slack or Telegram. For Slack follow the steps below. For Telegram link by QR code or phone. Enter the bot username, run the connection test and activate forwarding.
4. Message the bridge number from your everyday phone. Check **Message logs** if a reply does not arrive.

### Connect your own Slack account

After linking the bot and before testing, open the desired Slack chat and start a threaded reply with an actual @mention of that bot from the linked account. The bridge remembers that chat and mentions the bot on every message and file. Repeat in another chat to switch. Without a selection, messages go to the top level of the DM. To override the selection, set `SLACK_THREAD_PIN_CHANNEL_ID` to the DM ID and `SLACK_THREAD_PIN_TS` to the root message timestamp (e.g. `1234567890.123456`) and restart the services.

Slack replies require a public HTTPS endpoint. **Slack only** skips Telegram credentials entirely.

1. Open **Connections → Slack**. In [Slack apps](https://api.slack.com/apps) choose **Create New App → From a manifest**, select your workspace and paste the [JSON manifest](backend/public/slack-manifest.json).
2. Review the permissions and install as yourself. The app can read direct messages and send messages and files as you. Use a dedicated app for this installation and keep its credentials private.
3. Copy the **User OAuth Token** starting with `xoxp-` from **OAuth & Permissions** and the **Signing Secret** from **Basic Information**. Enter them in the dashboard and click **Connect Slack**. Check the displayed member and workspace. Credentials are encrypted in your installation’s database.
4. In Slack enable **Event Subscriptions**. Paste the dashboard’s webhook URL into **Request URL** and wait for **Verified**. Add `message.im` under **Subscribe to events on behalf of users**, save, and reinstall as yourself if prompted.
5. Choose **Finish setup**, enter the bot name or member ID, test and activate. The test sends `@bot Hi` from your Slack account. Replies from the selected bot in this DM can reach WhatsApp even if you started the conversation in Slack.
6. To switch an existing route, select the new account tab, choose **Change destination**, then test and activate. To disconnect, choose **Unlink Slack** and revoke access in Slack. If you started with Slack only, run `bash start.sh --telegram` in the project directory to add Telegram later.

### Send like the Slack app (optional)

Messages sent with the `xoxp-` token carry an app attribution, and some AI agents never receive or ignore them. If your bot answers you when you write to it in Slack but not when the bridge does, add a Slack client session. The bridge then posts messages and files with the same session the Slack app uses. Lookups, downloads and events keep using the `xoxp-` token.

1. Open `https://app.slack.com` in Chrome **with the same Slack account you connected** and open the workspace.
2. **Token:** open DevTools → Console, run this line and copy the result that starts with `xoxc-`:
   ```js
   JSON.parse(localStorage.localConfig_v2).teams[location.pathname.split('/')[2]].token
   ```
3. **Cookies:** you need both `d` and `dbd`. In DevTools → **Network**, filter by `api` and open any conversation. Right-click a request to `/api/...` → **Copy** → **Copy as cURL**. From its cookie part (`-b '...'`) take `d=xoxd-...` and `dbd=v1-...`. You can also paste the whole cookie value; the bridge keeps only those two.
4. In the dashboard open **Connections → Slack → Send like the Slack app**, paste the token and cookies and click **Save session**. The bridge checks that the session works and belongs to the same member.

> These values give full access to your Slack account. Keep them private. Signing out of that browser or changing your password ends the session, and sending then fails with `invalid_auth`. Repeat steps 2–4 and click **Replace session**. This is an internal Slack API without official support.

### Connect your own Signal account

Your messages can also go to any **Signal** number or username, such as an AI agent, **from your own Signal account**. Replies come back on WhatsApp. No keys or installer settings are needed.

1. Choose **Overview → Finish setup → Signal**, give consent and click **Show QR code**.
2. On your phone open Signal → **Settings → Linked devices → Link new device** and scan the code. Your account keeps working on your phone.
3. Enter the contact's number with its country code (`+20…`) or its username (`name.01`), then test and activate. The test sends `Hi` from your account; any reply within 2 minutes confirms delivery.

- The contact is resolved to its permanent Signal ID (ACI) once. Only its direct messages are read. Messages from friends, groups and what you type on your phone are dropped before anything is stored. Text, photos, video, audio, files, quotes and reactions travel both ways.
- signal-cli runs inside the same container on `127.0.0.1` only, because its API has **no authentication**. Never publish port `8091`. Your account keys live in the Docker volume under `/state/signal`; protect it like a password.
- signal-cli downloads the attachments of every message your account receives. The bridge deletes them after 72 hours.
- **Signal is available on x86-64 (Intel/AMD) servers and computers only.** signal-cli has no Linux build for ARM (Apple Silicon Macs, ARM cloud servers), so the option is hidden there. To hide it anywhere, add `BRIDGE_SIGNAL_ENABLED=false` to `.bridge.env` in the project directory and run the start command again.
- Signal removes linked devices when the phone has not opened Signal for about 30 days. If that happens, forwarding pauses and WhatsApp tells you to link again. **Unlink Signal** under **Connections** deletes the keys; also remove the device from Linked devices on your phone.
- Signal stops accepting old signal-cli versions after a few months. The version is pinned in `runtime/Dockerfile`, and running the install command again does **not** download a newer bridge. To update, replace the project folder with the latest copy (keep the Docker volume), stop the bridge and run the start command again so the image is rebuilt.

### Run on your computer instead

Install and open [Docker Desktop](https://www.docker.com/products/docker-desktop/), then [download the ZIP](https://github.com/abdomo77/wa-tg-bridge-personal/archive/refs/heads/personal.zip) and extract it. Open `Start.cmd` on Windows or `Start.command` on Mac. On Linux or Mac you can also run `bash start.sh` from the extracted folder. Leave the domain blank when prompted. Open [your dashboard](http://127.0.0.1:8000). Keep your computer awake and Docker running.

### Operation and privacy

- Run the same command or launcher again to start an existing installation. It reuses the downloaded files and saved account. Docker uses a separate volume and does not import an earlier manual installation.
- In the project directory (`~/personal-bridge` on the server), use `docker compose --env-file .bridge.env stop` to stop. Keep the Docker volume and its backups private. Deleting it removes the keys, sessions and database.
- To correct the Telegram API ID or hash, run `bash start.sh --telegram` in the project directory.
- If the URL fails, check DNS and ports, then run `docker compose --env-file .bridge.env logs --tail 50` in that directory. Never share logs, pairing codes or configuration files.
- The bridge processes and forwards messages and attachments to the selected provider and bot. Message text history is off by default. Delivery metadata, temporary files and sessions may remain on disk. Unlink devices in WhatsApp and Telegram before retiring the server.
- For custom integrations or installation without Docker, see the [manual guide](MANUAL.md).
