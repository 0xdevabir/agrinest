# AgriNest — 4-minute demo script

One story: **Rahim Mia**, a Boro rice farmer in Dhanikhola union, Trishal, Mymensingh. Every screen reads and writes his one field record.

## Before you start

- Reset the demo the morning of the pitch: `docker compose exec -T api php artisan migrate:fresh --seed --force`.
- `DEMO_LOGIN=true` on the demo server. Keep `SMS_DRIVER=log` so SMS codes appear on screen instead of going to a real phone.
- Open two browser windows on a phone-sized viewport: one for the farmer side, one for the officer side. Sign in to each with the one-tap demo buttons.
- Have the backup video ready in a tab. If the venue Wi-Fi fails, switch to a phone hotspot first, then to the video.
- Rehearse three times on the hotspot.

## The script

| Time | Who | Do | Say |
|---|---|---|---|
| 0:00 | — | Title slide | "Officers in Bangladesh cover 15–20 plots a day on foot. AgriNest puts every farmer's land, crop and problem on one map, in Bangla, and gets them an officer's answer the same day." |
| 0:20 | Farmer (Rahim) | Login page → **SMS কোড দিয়ে প্রবেশ** → 01700000005 → send code → type the code shown | "No password to forget. Rahim signs in with an SMS code, like bKash." |
| 0:35 | Farmer | Home map, units in **বিঘা / মণ** (profile) | "He sees his own paddy on satellite imagery, in bigha and maund, not acres." |
| 0:50 | Farmer | Scan a rice leaf photo. If the photo is dark or blurry, show the **আবার তুলুন** warning | "Our own model, trained on Bangladeshi field photos, gives a first look in seconds. The phone checks the photo first, so officers don't get blurry pictures." |
| 1:15 | District officer (Nasrin) | **রিভিউ** → open Rahim's rice blast scan → the **কপাইলট খসড়া** is ready → **খসড়া ঠিক আছে, পাঠান** | "The AI never has the last word. The officer sees a drafted reply built from the photo, the field's history and the weather, and sends it in one tap. The draft never contains doses: chemical advice cites BRRI/DAE and tells the farmer to confirm locally." |
| 1:45 | Upazila officer (Mahbub) | **পরামর্শ পাঠান** → crop rice → preview shows the farmer count → send | "Blast is spreading in Trishal. One message reaches every rice farmer in the upazila by SMS, even on a feature phone." |
| 2:05 | Farmer | **সার হিসাব** on Rahim's plot | "Rahim gets the exact kg of urea, TSP and potash for his land from the BRRI recommendation, with the urea split by date, and what it costs." |
| 2:25 | Farmer | **খরচ-আয়ের খাতা** → his Boro season costs → profit per bigha | "He writes down seed, fertilizer, labour and irrigation. When he sells on the AgriNest market, the sale is added automatically as verified income." |
| 2:45 | Farmer | **কৃষি পাসপোর্ট** → farm diary section | "His seasons, scans, officer visits, sales and costs become a signed Krishi Passport he can share with a bank for a loan." |
| 3:00 | Union officer (Shirin, SAAO) | **প্রণোদনা** → Boro seed program → Rahim (approved) → **হস্তান্তর** → send code → enter the code | "Government incentives go to the farmers the land record says are eligible. Land added just before a program is flagged. The handover counts only when the farmer reads out the code from his own phone. No ghost beneficiaries." |
| 3:30 | District officer | Incentive list → **CSV**; dashboard map | "Every approval, handover and verdict is audited and exports for DAE reporting. Aggregate views stop at upazila level to protect farmers." |
| 3:45 | — | Closing slide | "Scan, AI first look, officer verdict, map, yield, market: one record per farmer, Bangla first, and every external service has a cached fallback." |

## If something breaks

- **Model service down**: the scan still gets a first look from Nova or the colour check, labelled as such. Say so; it is one of the fallbacks.
- **No network**: the scan is queued offline and uploads later. Show the queue badge.
- **Weather or prices stale**: the screen shows a "cached" label. Point to it.
- **A demo login fails**: use the SMS code sign-in with the demo phone numbers in the README.

## Numbers to have ready

- Model: macro-F1 0.756 on held-out Bangladeshi field photos (`ml/README.md`).
- Officer levels: district, upazila, union (SAAO), each seeing only their area.
- SMS codes: 6 digits, valid 5 minutes, 5 tries, stored hashed.
