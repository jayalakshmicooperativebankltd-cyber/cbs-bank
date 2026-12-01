# JLK Bank SMS Relay — Android Studio SOURCE PROJECT (NOT COMPILED APK)

This is a complete, standalone Android Studio source project for **Bank SMS Relay only**. It does not replace the customer Android PWA, nor does it provide a bank-signed transaction callback. It uses the `/api/relay/savings-qr/sms` API included in `JAYALAKSHMI_BRANCH_SAVINGS_QR_PATCH_V1.zip`.

**Status:** Code supplied; Android compilation and on-device tests have NOT been run in this workspace because Android SDK / Gradle tooling is not installed and Google artifact servers are not accessible. Developer must build and test before deployment.

## డెవలపర్ APK ఎలా తయారు చేయాలి

1. Open **Android Studio** on a computer with internet, Android SDK Platform **35**, Build Tools and JDK **17** installed.
2. Open this project folder, and let Android Studio download the dependencies (Android Gradle Plugin **8.7.3**, Kotlin **2.0.21**, WorkManager **2.10.0**). Use a compatible Gradle **8.9** installation. A Gradle wrapper binary is not bundled; generate a wrapper with `gradle wrapper --gradle-version 8.9` if needed.
3. In Android Studio: **Build → Build Bundle(s) / APK(s) → Build APK(s)**. Debug APK is at `app/build/outputs/apk/debug/app-debug.apk` after a successful build.
4. For deployment, use **Build → Generate Signed Bundle / APK → APK** with YOUR organization's secure signing keystore. Do not distribute a debug APK as a final banking app.
5. Install only on the Society-owned Android phone holding the bank SMS SIM; request RECEIVE_SMS permission explicitly. Device must have internet. Disable battery optimization for the relay where approved by your device administrator.

## Phone setup

1. Configure **Super Admin → Branch Savings QR** and enter the actual allowed SMS sender ID (from an authenticated bank notification; verify whether it is ICICIB, INDUSB, etc.; do not guess based on the VPA).
2. Configure server `.env`: `SAVINGS_QR_RELAY_HMAC_MASTER` 32+ random characters. Run the patch SQL migration first.
3. Register a new device under Super Admin → QR Service → SMS Relay Devices. Copy `device_code` and `api_secret` immediately; the secret is displayed **only once**.
4. In the app: CBS API URL e.g. `https://api.yourdomain.in`, device code, API secret, allowed bank SMS sender. Save. Grant SMS permission. Enable forwarding.
5. **A phone cannot reach your PC's `127.0.0.1:8086`.** Publish the CBS through a properly secured HTTPS endpoint accessible from the mobile network; never bypass TLS verification or forward bank SMS to an untrusted endpoint.
6. Test with an authorized bank SMS. Super Admin should see the relay event `PENDING_BANK` or `UNMATCHED`; **balance must not change** merely because SMS arrived.

## Important limitations

- No APK is in this ZIP: this is Android Studio source, to be compiled and signed on the developer's PC.
- No original Android SMS Relay app was present in the CBS ZIP. This is a new standalone replacement project, not an update to your existing APK.
- Bank SMS sender/UTR formatting may vary and needs UAT. The app filters only allowed senders, credit-looking SMS with UTR/RRN/UPI reference, and never forwards OTP content.
- Android/Google Play restrict SMS permissions. Confirm your distribution and device-management method with the developer; private enterprise deployment may be appropriate. User consent required.
- Sending SMS only creates a **PENDING** event. Customer savings ledger credit requires authenticated bank callback, unambiguous member reference and server-side anti-duplicate checks.
- Worker retries can be delayed by OS background execution and battery restrictions. Test on the actual device.
- No bank UAT, functional device test, signed release APK, or production approval performed.
- Do not hardcode credentials in source control or take screenshots of API secrets.

## Project source summary

- `MainActivity.kt`: secure setup UI, permission request, enable/disable and last operational status
- `RelayConfig.kt`: credentials encrypted using Android Keystore AES-256-GCM
- `BankSmsRelayReceiver.kt`: bank sender allowlist and credit message filter
- `BankSmsRelayWorker.kt`: HTTPS HMAC-SHA256 delivery to the patched CBS endpoint
- `RelayStatus.kt`: local operational status, without storing account data in display

Backend endpoint and headers match the delivered PHP patch. This module is NOT a merchant soundbox, customer UPI app, QR generator or banking payment verifier.
