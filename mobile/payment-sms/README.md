# Payment SMS (Android)

Runs on the phone that holds the wallet SIMs. It sends each bKash / Nagad /
Rocket / Upay SMS that carries a transaction ID to the billing server
(`api/payment-sms`), which matches it to a customer and recharges the account
(`system/autoload/ManualPayment.php`). Nothing else on the phone is sent; wallet
OTPs have no transaction ID and stay on the phone.

An SMS is stored on the phone first and kept until the server confirms it. The
inbox is checked again every 15 minutes or so for anything missed. SMS received
before the first setup are never sent.

## Build

    export JAVA_HOME=<JDK 17> ANDROID_HOME=~/Library/Android/sdk
    ./gradlew testDebugUnitTest assembleDebug

The APK is `app/build/outputs/apk/debug/app-debug.apk`. An update installs over
the old app only if it was built with the same signing key (same computer).

## Set up the phone

1. Install the APK. If Android blocks the SMS permission for an app installed
   from a file: App info → ⋮ → Allow restricted settings.
2. In the billing panel open **Payments** and copy the **SMS forwarder address**.
3. Paste it into the app and tap **Save and test**.
4. Tap **Allow reading SMS** and **Allow running in background**. On Xiaomi, Oppo,
   Vivo and Realme also turn on Autostart for the app in the phone's settings.
5. The status must say **Working**. Send a small real payment to try it.

Do not "Force stop" the app: Android then blocks it until it is opened again.
