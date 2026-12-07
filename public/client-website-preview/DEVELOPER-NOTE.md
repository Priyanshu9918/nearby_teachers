# Nearby Teacher website: changes to make in the live code (3 Dec 2026)

These changes were made to the static page copies ("Nearby Teacher Website Pages"). Please make the same changes in the real website code and page templates, in every language.

## 1. Worldwide, not India-only
- **Home page, "Find teachers by place":** do not show a fixed list of cities. Show the places nearest the visitor (from their location or IP), falling back to the places with the most teachers worldwide.
- **Home page, "Recently joined":** show teachers who recently joined near the visitor first, not a fixed region.
- **Fees:** show each teacher's fee in that teacher's own currency. Do not assume ₹.
- **Stats box:** replace "65 countries" with "Worldwide / teachers & students" (Hindi: "दुनिया भर में / टीचर और स्टूडेंट").
- **Form hints:**
  - Franchise "Where do you want the franchise?" → "Your city, area and country" (Hindi: "आपका शहर, इलाका और देश").
- **Privacy Policy example:** "Maths tuition in Bithoor" → "Maths tuition in [your village or area]".

## 2. No office address
- Remove the Alambagh, Lucknow office address from the Contact page.
- Remove the `address` block from the Organization structured data (JSON-LD) on the home page.

## 3. Contact details
- Email everywhere: **info@bsledtech.com** (replaces teachers@britishschooloflanguages.com and support@bsl.international).
- WhatsApp: **https://wa.me/918960000014**

## 3a. App store links
- "Google Play" and "App Store" buttons on the Get the app page and the home page must open the stores directly:
  - Android: https://play.google.com/store/apps/details?id=com.bsl_nearbyteacher
  - iPhone: https://apps.apple.com/us/app/nearby-teacher-find-a-tutor/id6831135816
- Footer on every page: a "Get the app" column (Hindi: "ऐप डाउनलोड करें") with "Android app (Google Play)" and "iPhone app (App Store)" linking to the stores.
- The Get the app page also shows a QR code for each store (brand/qr-android.png, brand/qr-iphone.png).

## 3b. Become a teacher page
- Remove the "Want help getting listed?" call-back form and the "Ask BSL to call me" button that jumps to it (English and Hindi).

## 3c. Apply for a job page removed
- Delete the "Apply for a teaching job" page (/apply-for-a-job, every language) and redirect its address to /teach.
- Remove every link to it: footer "Apply for a job", the "Apply for a job" button in the home page "Work with BSL" box and on the Franchise page, and the "Apply for a job →" link on Become a teacher.
- "Work with BSL" text is now: "Open a British School of Language franchise in your city." (Hindi: "अपने शहर में British School of Language की फ्रेंचाइज़ी खोलें।")

## 3d. More pages removed
- Removed: Franchise, All subjects, Online subject pages, Teacher page, City page and City feed (every language).
- Removed every link to them: "Subjects" in the top menu, footer "All subjects", "Online classes", "BSL courses" and "Franchise", the home page "Work with BSL" box, "See all subjects →", "All 26 BSL courses", "View profile" buttons and teacher-name links on listing cards, "Maths tuition — online →" links.
- Subject category tiles on the home page stay, but no longer link anywhere.
- **Teacher pages: wait for Prateek's confirmation before removing them from the live site** — the app, brochure and messages promise every teacher their own web page.

## 3e. Location pages removed
- Removed every location page from the sample: All locations, country, district, village, and "Subject in a location" pages (every language).
- Removed the "Locations" item from the top menu and footer, the empty footer "Find" column, and the home page "Find teachers by place" section.
- **Wait for Prateek's confirmation before removing location pages from the live site** — the location and subject-in-location pages are how teachers get found on Google, which the app, brochure and messages promise.

## 4. Brand
- **Logo:** use the app's NT icon (white "NT" on blue #2C57BE, the same as the app launcher icon / nt_logo.jpeg) in the header, favicon and app icons (brand/logo.png, icon-192.png, icon-512.png, favicon-48.png).
- **Line under the name:** "Nearby Teacher **by BSL**" (Hindi: "BSL द्वारा"). Do not write "by British School of Language" there.
- **School name, wherever it is written in full:** "British School of Language" (singular), never "Languages".
- **Tagline:** "Find the right teacher in 30 seconds" (Hindi: "30 सेकंड में सही टीचर ढूँढें").

## 5. Colours
- Main colour is the NT logo blue **#2C57BE** (hover #234AA3, dark #1B3A80 for the footer, light tint #E6EDFB).
- Blue bands use marigold **#F2B630** buttons; light text on blue is #D6E0F7.
- Backgrounds: light blue-grey #F7F9FC / #EEF2FA.
- `theme-color` meta: #2C57BE.
- The updated `assets/site.css` from the page copies can be used as the reference.

## 6. Privacy, Terms and Safety
- Replace the Privacy Policy and Terms of Service with the new versions in the page copies. They describe what the app actually does (guest browsing, OTP/Google sign-in, date of birth and WhatsApp parental consent for under-18s, profiles, location, messages, city feed review, reports, referrals, push notifications, "Add to calendar") and remove the draft notes, BSL Verified and reviews.
- **Terms page removed (3 Dec):** delete /terms from the website and its footer link. In the app, change "I agree to the Terms & Conditions" (sign-up) and "Please agree to the terms before publishing" (teacher profile) so they link to the **Safety** page and the **Privacy Policy** instead of /terms, e.g. "I have read the Safety guidelines and Privacy Policy".
- Add a new **Safety** page (/safety, English and Hindi) and a "Safety" link in the footer.
- Remove "then by reviews" and "BSL Verified" from About, FAQ and Become a teacher.
- **App tagline:** the app text says "Find a nearby teacher in 30 Secondscx." — change it to **"Find the right teacher in 30 seconds"** (the tagline used on the logo images, website, brochure and messages).
- **App changes to match:** remove the review screens ("Leave a review", "Reviews") and the BSL Verified wording in the in-app safety disclaimer, so the app matches the website.
