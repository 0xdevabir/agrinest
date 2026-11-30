# Competitive landscape & hackathon strategy

Researched 30 Nov 2026. Most traction numbers are what companies report about themselves; "unknown" means we found no reliable figure.

## 1. Bangladesh players

| Player | What it does | Traction (reported) | Model | Gap vs AgriNest |
|---|---|---|---|---|
| **iFarmer** | Inputs, market linkage, finance through retailers | 300k farmers, 24k retailers; raised $2.1M (2022), $500k (2025), $1.5M from Symbiotics (Apr 2026) ([FE](https://today.thefinancialexpress.com.bd/print/swiss-firm-symbiotics-to-invest-15m-in-ifarmer-to-strengthen-bds-agricultural-value-chain-1776358843)) | Input and produce margin, finance | No AI diagnosis reviewed by officers, no B2G oversight, no field maps |
| **WeGro** | Crowd- and bank-funded farm finance with buy-back | 4–5k farmers ([UNDP](https://www.undp.org/node/409441)) | Finance spread | Finance only |
| **Agrigate** | QR traceability | Claims 15k farmers | B2B | No advisory |
| **Agroshift** | B2B sourcing | $1.8M pre-seed, ADB Ventures | Supply-chain margin | Serves buyers, not farmers |
| **Dr. Chashi** | Bangla AI disease detection and advice | 50k+ downloads ([Daily Star](https://www.thedailystar.net/supplements/climate-heroes/news/dr-chashi-revolutionising-agriculture-through-ai-3837206)) | Unknown | **Closest competitor.** No officer review, no government dashboard, no market |
| **ACI Fosholi** | Advisory app plus paid expert | ~105k farmers (2018–19) | Input-company marketing | Tied to an input seller; current status unknown |
| **mPower** (Shufola, GeoPotato) | Crop- and stage-specific weather advice by IVR and SMS | Unknown | Donor and NGO contracts | Run as projects; no product or market |
| **Green Delta / SBC** index insurance | Automatic weather-index payouts | 214k farmers ([UNDP](https://www.undp.org/node/557341)) | Premiums | **Partner:** our field data improves their index |
| **Plantix** | Photo diagnosis | BD is a minor market (~80% of users in India) | Input retail; owned by agrochemical firm HELM | Conflict of interest; no local officer; Bangla unconfirmed |
| **Krishoker Janala** (a2i/DAE) | Farmer picks the matching symptom picture | Unknown | Government | Not AI; weak UX |
| **Krishi Batayon / BAMIS** | Extension and agromet portals | Unknown | Government | Portals, not workflows |
| **Krishi Call Centre 16123** | Phone advice | 92k calls/yr, understaffed | Government | Cannot scale without more staff → **we triage for them** |
| **BRRI Rice Solution** | Rice pest photo diagnosis | Unknown | Government | Rice only; no follow-up loop |
| **Krishok Card** (DAE, 2026) | Farmer ID and subsidy delivery; weather SMS | Target 16.5–27.5M | Government | No advisory layer → **we plug into it** |

Sector context: Bangladeshi agritech has raised only about $20M in total ([B-Briddhi](https://sie-b.org/wp-content/uploads/2025/01/B-Briddhi-Agritech-Landscape-Study-In-Bangladesh-FINAL.pdf)).

## 2. Global references

| Product | How it makes money | Lesson for us |
|---|---|---|
| **Plantix** | Free diagnosis; earns on retailer sales | Advice is compromised by pesticide-company ownership |
| **CropIn** | Moved from farmer app to B2B SaaS for agribusiness, banks and governments | Institutions pay; farmers don't |
| **DeHaat** | Village franchise centres; ~₹3,000 Cr revenue, profitable Q1 FY26 | People in the loop are what scaled it |
| **Kisan e-Mitra** | Government voice chatbot in 11 languages | Governments adopt voice AI that runs on their own systems |
| **Digital Green FarmerChat** | GPT with local knowledge; 1.6M farmers | Grant-funded |
| **Wadhwani AI CottonAce** | AI pest counts from trap photos; extension workers review results on officer dashboards; $3.3M Google.org grant to scale into government | **Closest global precedent for our officer-review model** |

## 3. Gap matrix

✓ = has it, ~ = partial, ✗ = doesn't, ? = unknown

| Capability | Dr. Chashi | Plantix | iFarmer | Fosholi | Krishoker Janala | BRRI Rice Solution | mPower | Krishok card | **AgriNest** |
|---|---|---|---|---|---|---|---|---|---|
| Bangla AI photo diagnosis | ✓ | ~ | ✗ | ✗ | ✗ | rice only | ✗ | ✗ | ✓ |
| **Officer review + audit trail** | ✗ | ✗ | ✗ | ~ | ✗ | ✗ | ✗ | ✗ | **✓** |
| Map field boundaries | ✗ | ~ | ✗ | ~ | ✗ | ✗ | ~ | ✗ | **✓** |
| Stage-aware weather alerts | ✓ | ✗ | ✗ | ✓ | ✗ | ✗ | ✓ | ~ | ✓ |
| Yield estimate | ✗ | ✗ | ✗ | ✗ | ✗ | ✗ | ✗ | ✗ | **✓** |
| Marketplace + government bids | ✗ | ✗ | ✓ | ✗ | ✗ | ✗ | ✗ | ✗ | **✓** |
| **National B2G dashboard** | ✗ | ✗ | ✗ | ✗ | ✗ | ✗ | ~ | ~ | **✓** |
| Agent-assisted onboarding | ✗ | ✗ | ✓ | ✓ | ✗ | ✗ | ✓ | ✓ | ✓ |
| Offline / low bandwidth | ? | ~ | ? | ? | ✗ | ? | ✓ IVR | ✓ SMS | **must build** |
| Bangla voice | ? | ✗ | ✗ | ✗ | ✗ | ✗ | ✓ IVR | ✗ | **should add** |

**The gap nobody in Bangladesh fills:** one loop where every step is logged. The AI takes a first look, a DAE officer gives the verdict, and the result lands on the field's map record. That record then feeds weather, yield and market data for the same field, and everything rolls up to a national dashboard.

## 4. What wins AI hackathons

- **What judges usually score:**
  - impact
  - innovation
  - technical depth
  - usability
  - feasibility and scale
  - business model
  - presentation
- **A working demo beats perfect code.** Remove anything that could stall the demo.
- **The format of this event:**
  - CloudCamp's International AI Builders Congress 2026, final on 26 Dec 2026 at DIU Smart City, Savar.
  - The team track asks for a "production-ready AI product" ([listing](https://happeningnext.com/event/international-ai-builders-congress-2026-eid3a0du8w1gw); aggregator, unconfirmed).
  - The 2026 BuildFest champions built human-centred AI products ([Dhaka Tribune](https://www.dhakatribune.com/amp/business/412571/daffodil-international-university-triumphs-at)).
- **How teams lose:**
  - An LLM wrapper with no domain data or evaluation.
  - Many half-built features.
  - A demo that depends on the network.
  - No real user.
  - Asking poor farmers to pay.
  - No answer to "what if the AI is wrong?"
  - AV failures on the day.
- **Plain disease detection is table stakes.** Winners pair AI with a real stakeholder workflow, measured impact and a path to government or market.

## 5. Positioning

> **AgriNest is Bangladesh's Bangla-first, map-first farm operating system. The AI takes the first look and a DAE officer gives the final word.** Every scan, alert, yield estimate and sale is tied to a real field on the map and rolls up into a live national dashboard. It connects Farmer Card holders, an overloaded extension service and the market in one auditable loop.

**Three differentiators:**

1. **AI reviewed by officers, with a tamper-evident audit trail.** Advice is safe and accountable, and officers' corrections become training labels (the same model as Wadhwani CottonAce).
2. **One field record, many lenses.** Weather, disease, yield and market all attach to the same field polygon and roll up from union to upazila to national level.
3. **Fits the government's plans, with no conflict of interest.** Revenue comes from B2G licences plus a market commission; the farmer app is free. We don't sell pesticides, unlike Plantix/HELM and ACI.

**To close before the final:**

- Bangla voice
- Offline mode
- How we plug into the Krishok Card and 16123
- Insurance tie-in slide
- Honest model accuracy
- A letter from a DAE or Upazila Agriculture Officer
