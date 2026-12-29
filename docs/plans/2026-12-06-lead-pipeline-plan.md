# SeaServe lead pipeline: দুই ফেজের প্ল্যান (৬ ডিসেম্বর ২০২৬)

## মূল সিদ্ধান্ত: Laravel-এই থাকবে, নতুন ভাষায় লিখব না

- Mailer (Laravel) এখন live এবং চলছে: lead, vessel call, ৩ ধাপের email sequence, Inbox, reply ধরা, unsubscribe, Keywords, Analyzer, KPI। পাশে 263টা test আছে।
- পুরোটা Python বা Node-এ নতুন করে লিখলে মাসের পর মাস লাগবে, কিন্তু নতুন কোনো ক্ষমতা আসবে না।
- এই প্রজেক্টের কঠিন ধাপগুলো (MarineTraffic, Equasis, LinkedIn, WhatsApp) কঠিন ওই সাইটগুলোর **ব্যবহারের নিয়মের (terms of use)** কারণে, PHP-র কারণে না। কোন ভাষায় লিখি, তাতে এই বাধা বদলায় না।
- PHP দুর্বল শুধু একটা জায়গায়: browser চালিয়ে বড় আকারে scraping। সেটা এখন Chrome extension (SERP Scrapper) করে। পরে সত্যিই server-এ বড় আকারে crawl দরকার হলে **একটা ছোট Python (Playwright) worker** যোগ হবে।
  - Worker নিজের আলাদা ছোট server-এ চলবে, ২৫টা সাইট থাকা VPS-এ না।
  - যা পায়, সেটা Laravel-এর import-এ পাঠাবে। সব data থাকবে এক জায়গায়, Laravel-এ।

## এখনকার অবস্থা ("email result zero" আসলে কী)

Live-এ ৬ ডিসেম্বরের হিসাব:

- প্রথম mail গেছে **৫ ডিসেম্বর দুপুর ১২টায়**, মানে মাত্র এক দিন আগে।
- ৭৪টা প্রথম mail গেছে। ১২৪টা follow-up এখনো সামনে আছে।
- আসল reply: **০টা**। স্বয়ংক্রিয় reply বা bounce: ১৩টা।
- **৯টা lead bounce করেছে।** ৭৪টার মধ্যে এটা প্রায় ১২%, অনেক বেশি। ২-৩%-এর বেশি bounce হলে mail spam-এ যেতে শুরু করে।

**সিদ্ধান্ত:** mail ঠিকমতোই যাচ্ছে। এক দিনে "zero" বলা যায় না, অন্তত ২ সপ্তাহ আর ৩টা ধাপ শেষ হলে বোঝা যাবে। এখনকার আসল সমস্যা ঠিকানার মান (bounce)। তাই Phase 1-এ email ঠিকানা যাচাই করা আগে আসবে।

## Phase 1: যে জাহাজ বাংলাদেশে আসছে, তার পেছনের মানুষদের ধরা

| ধাপ | উৎস | স্বয়ংক্রিয় করা যায়? | কী বানাব |
|---|---|---|---|
| ১. আগামী ৩০-৬০ দিনে আসা জাহাজের তালিকা | MarineTraffic | **Scraping নিষেধ**, তারা জোরে block করে | Paid account-এর export (CSV) বা তাদের paid API। পাশাপাশি দেখতে হবে Chittagong Port Authority বিনা পয়সায় expected-vessel বা berthing তালিকা দেয় কিনা (এখনো যাচাই হয়নি)। এখনকার Vessel Sheet import-এ **IMO নম্বর** কলাম যোগ করব। |
| ২. Owner, ISM manager, ship manager | Equasis | হাতে খোঁজা বিনা পয়সায় চলে, **বড় আকারে টেনে নেওয়া নিয়মবিরোধী** | প্রতিটা জাহাজের পাশে "Open in Equasis" বাটন (IMO দিয়ে)। Team তথ্য দেখে ঘরে লিখবে। কোম্পানি একবারই রাখা হবে (একই manager-এর অনেক জাহাজ)। Equasis-এ সাধারণত email থাকে না, থাকে নাম আর ঠিকানা। |
| ৩. ওই কোম্পানির department-এর মানুষ (নাম, email, phone) | LinkedIn ইত্যাদি | **LinkedIn scraping করলে account ban হয়** | (ক) Team হাতে খুঁজে একটা ফর্মে বসাবে, department বেছে। (খ) Paid enrichment API (Hunter, Apollo বা এরকম): কোম্পানির domain দিলে email দেয়। এটা সাধারণ HTTP call, Laravel থেকেই করা যায়। |
| ৪. Email যাচাই | — | হ্যাঁ | পাঠানোর আগে প্রতিটা ঠিকানা যাচাই করা (verification API বা MX check)। Bounce ১২% থেকে নামাতে হবে। |
| ৫. Email sequence | Mailer | আছে | যেমন চলছে। |
| ৬. WhatsApp | — | **অজানা নম্বরে বাল্ক message পাঠালে নম্বর ban হয়।** Official Cloud API-তে approved template আর marketing-এর অনুমতি (opt-in) লাগে। | Lead-এর পাতায় "WhatsApp" বাটন থাকবে, যা লেখা-সহ `wa.me` link খোলে। Staff নিজের business phone থেকে এক ক্লিকে পাঠাবে, তারপর ফল লিখে রাখবে (পাঠানো হলো / উত্তর এল / নম্বরে WhatsApp নেই)। ২-৩ দিন পর follow-up-এর কাজ নিজে থেকেই আসবে। VPS-এ যে WhatsApp bridge আছে, সেটা দিয়ে কখনো এ কাজ করা যাবে না। |
| ৭. Call | — | হাতে | "আজকের call" তালিকা। প্রতিটা call-এ তিনটা প্রশ্নের উত্তর বাটন দিয়ে রাখা হবে: ঠিক মানুষ কিনা, দরকার আছে কিনা, নতুন contact। |
| ৮. Quotation | — | — | Reply আসা lead-এ ধাপ রাখা: quoted / won / lost, আর টাকার অঙ্ক। |

**বানানোর ক্রম:**
1. Vessel import-এ IMO কলাম, আর "Open in Equasis" বাটন।
2. কোম্পানি (owner/manager/ISM) একবার রাখা আর জাহাজের সাথে জোড়া।
3. পাঠানোর আগে email যাচাই।
4. Contact ফর্ম (department অনুযায়ী)। Enrichment API, যদি বাজেট থাকে।
5. WhatsApp আর call-এর কাজের তালিকা, ফল লেখার ব্যবস্থাসহ।
6. Quotation-এর ধাপ আর Dashboard-এ তার হিসাব।

## Phase 2: যেসব দেশে শিপিং কোম্পানির অফিস বেশি, সেখানে "আমাদের agent তালিকায় রাখুন"

**যা আগে থেকেই আছে:** Keywords (দেশ × keyword), SERP Scrapper extension দিয়ে Google search, Analyzer, website checker (email আর social link খোঁজে), Mailer।

**যা বাকি:**
1. **আলাদা campaign।** এখন sequence-এর ধাপ শুধু department অনুযায়ী, campaign বলে কিছু নেই। Phase 2-এর mail Phase 1 থেকে আলাদা: "এই রুটে জাহাজ থাকলে quotation দিন, না থাকলে আমাদের Bangladesh agent তালিকায় রাখুন"। তাই প্রথম কাজ campaign অনুযায়ী আলাদা sequence।
2. **Bing আর Maps।** Bing-এর জন্য extension-এ নতুন search যোগ করা যায়। Google Maps-এর data আইনসম্মতভাবে পাওয়ার পথ Places API (paid)।
3. **Shipping directory।** বেশিরভাগ directory scraping নিষেধ করে। তাই CSV import (হাতে বা কিনে আনা তালিকা) থেকে Analyzer-এ পাঠানো হবে।
4. Analyzer আর checker যেমন আছে, সেভাবেই data যাচাই হয়ে lead-এ যাবে।

## টাকা লাগে বা সিদ্ধান্ত লাগে যেগুলোতে

1. **MarineTraffic:** paid account বা API কেনা হবে? নাকি port-এর বিনা পয়সার তালিকা দিয়ে শুরু?
2. **Contact খোঁজা:** শুধু হাতে খোঁজা, নাকি paid enrichment API (মাসিক খরচ)?
3. **Email যাচাই:** verification সেবার খরচ (প্রতি ঠিকানায় অল্প কিছু)।
4. **WhatsApp:** staff-এর হাতে পাঠানো (`wa.me`, খরচ নেই), নাকি official Cloud API (template অনুমোদন আর প্রতি message-এ খরচ)?
5. Python worker আর তার আলাদা server: এখন লাগবে না। Extension আর API দিয়ে না চললে তখন ভাবা হবে।

## সিদ্ধান্ত (৬ ডিসেম্বর)

1. **জাহাজের তালিকা:** MarineTraffic-এর mobile paid subscription আগে থেকেই আছে।
   - পথ: extension-এ "Send to Mailer" clipper। Team নিজে পাতা খুলবে, আর extension শুধু খোলা পাতার তালিকা mailer-এ পাঠাবে। নিজে থেকে চলা কোনো bot থাকবে না।
   - আগে যাচাই করতে হবে mobile subscription দিয়ে ওয়েবসাইটে Expected Arrivals দেখা যায় কিনা।
   - বিকল্প বিনা পয়সার উৎস:
     - VesselFinder-এর port পাতা (বিনা পয়সায় সীমিত তালিকা দেখায়)।
     - CPA-র "vessels due at outer anchorage" PDF। ২০২৬-এর তালিকা অনলাইনে পাওয়া যায়নি, local agent-দের কাছে চাওয়া যায়।
2. **Contact খোঁজা, বিনা পয়সায়:**
   - Equasis থেকে manager কোম্পানির নাম আর ঠিকানা নেওয়া।
   - কোম্পানির website থেকে এখনকার checker দিয়ে email বের করা।
   - SERP extension দিয়ে Google-এ `site:linkedin.com/in "<company>" crewing OR technical OR purchasing` খুঁজে নাম বের করা। এতে Google-এর ফল পড়া হয়, LinkedIn-এ scraping হয় না।
   - নাম থেকে কোম্পানির email-এর ধরন (first.last@) অনুমান করা, তারপর যাচাই।
   - Hunter, Snov, Skrapp-এর বিনা পয়সার মাসিক credit, ছোট সংখ্যার জন্য।
3. **Email যাচাই, বিনা পয়সায়:** mailer-এর ভেতরেই SMTP check। ঠিকানার mail server-এ সংযোগ করে "এই mailbox আছে কিনা" জিজ্ঞেস করা হয়, mail পাঠানো হয় না।
   - Live-এর ৯টা bounce-এর সবগুলোর domain-এ MX record ঠিক আছে। bounce কোডগুলো ছিল 5.1.1 আর 5.4.1, অর্থাৎ mailbox নেই বা প্রাপক প্রত্যাখ্যাত। তাই শুধু MX check দিয়ে একটাও ধরা যেত না।
   - VPS থেকে port 25 খোলা (Gmail-এর server উত্তর দিয়েছে)।
   - সীমা: দিনে অল্প সংখ্যক যাচাই, যাতে VPS-এর IP-র সুনাম নষ্ট না হয়।
   - যে server সব ঠিকানাই গ্রহণ করে (catch-all), সেখানে ফল আসবে "unknown"।
4. **WhatsApp:** team হাতে পাঠাবে, দিনে ৫০টা। Mailer প্রতিদিন ৫০টা lead-এর তালিকা দেবে, সাথে লেখাসহ `wa.me` link আর ফল লেখার বাটন।
