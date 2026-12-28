# Payment SMS (iPhone)

Same job as `mobile/payment-sms` (Android). iOS lets no app read SMS, so a
Shortcuts automation hands each message to this app. The app keeps the ones with
a transaction ID, sends those from a wallet to `api/payment-sms`, and retries
until the server confirms. Prefer the Android app where possible: iOS decides when
a failed send is retried (or open the app), and there is no inbox to re-check.

## Build and install

    swiftc PaymentSMS/Core.swift Tests/main.swift -o build/coretest && build/coretest
    xcodebuild -project PaymentSMS.xcodeproj -scheme PaymentSMS \
      -destination 'id=<iPhone UDID>' -derivedDataPath build/dd -allowProvisioningUpdates build
    xcrun devicectl device install app --device <iPhone UDID> \
      build/dd/Build/Products/Release-iphoneos/PaymentSMS.app

Signed with a free Personal Team, the app **stops opening after 7 days** and must
be built and installed again. A paid Apple Developer account makes that a year.

## Set up the iPhone

1. Settings → General → VPN & Device Management → trust the developer.
2. Open Payment SMS, paste the SMS forwarder address (billing panel → Payments),
   tap **Save and test**.
3. Follow "Connect to Messages" in the app. Choose **Run Immediately**.
4. Send a small real payment. If the sender shows wrongly in the app, the payment
   waits on the Payments page instead of recharging.
