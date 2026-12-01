# జయలక్ష్మి CBS V7 – ఒకే Master ZIP

సార్: V7 సాఫ్ట్‌వేర్‌లోనే పాత V8 Accounting/Holds/GST మరియు కొత్త Product Subaccount Ledger కలిపాం. కొత్త లోన్/గోల్డ్ లోన్‌కు సపరేట్ అంతర్గత JLV Ledger, కొత్త RD/FDకు వేరే ledger, వడ్డీ రేటు snapshot, వడ్డీ/అసలు చెల్లింపులు, వేరే స్టేట్‌మెంట్ PDF ఉన్నాయి. Super Adminలో rate/config, Branch Adminలో RD/FD ఖాతా ఓపెన్ & fund, Customer Web/Android/iPhoneలో తమ స్టేట్‌మెంట్లు, Collection Appలో తమ బ్రాంచ్ లోన్ వివరాలు కనిపించే కోడ్ ఉంది.

**ఇది మీ సర్వర్‌లో ఆటోమేటిక్‌గా ఇన్‌స్టాల్ కాలేదు.** డెవలపర్ ప్రస్తుతం ఉన్న డేటాను బ్యాకప్ తీసుకొని staging సర్వర్‌లో పై `INSTALL_FINAL_V7_ACCOUNTING_PRODUCT_LEDGER.md` ప్రకారం V8 + Product migrations చేసి అన్ని ట్రాన్సాక్షన్లను టెస్ట్ చేయాలి. పాత database.sqlను live DBలో మళ్లీ import చేయకండి.

**JLV నంబర్ బ్యాంకు ఇచ్చిన Virtual Account కాదు**; దాని మీద UPI/NEFT ఇవ్వకండి. ప్రతి పథకానికి బ్యాంకు VA కావాలంటే బ్యాంకు అధికారిక CMS/API allocation, MIS/webhook mapping అవసరం. పాత లోన్ల వడ్డీని ఆటోమేటిక్‌గా మార్చలేదు. కొత్త RD/FD పథకాలు మొదట OFFలో ఉంటాయి. Android/iOS ఇక్కడ PWA; native APK/IPA కాదు.

PHP `bin/preflight_product_subaccounts_v7.php` పాస్ అయినా bank API/live DB & customer-money UAT విడిగా చేయాలి.
