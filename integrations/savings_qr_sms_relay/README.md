# Existing Android bank SMS relay — source integration sample

No source for the separate SMS app is included in the original ZIP. This sample is **not a compiled APK**. Integrate into existing Android app with WorkManager and AndroidX security-crypto dependencies. Provide a private setup screen that calls `RelayConfig.configure(context, "https://<CBS_API_HOST>", deviceCode, apiSecret, bankSmsSender)`. Obtain one-time device credentials from Super Admin. Never hardcode secrets, allow HTTP, forward OTP, or ignore Android SMS-permission policy/consent.

Phone sends only bank-sender credit messages via HTTPS with timestamp + unique nonce + HMAC of exact JSON. The backend stores hash/structured hints, never the raw full SMS. SMS is NOT authoritative and never credits the Savings ledger.
