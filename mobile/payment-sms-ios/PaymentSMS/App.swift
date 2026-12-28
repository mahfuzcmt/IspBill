import AppIntents
import BackgroundTasks
import SwiftUI

enum Shared {
    static let refreshID = "com.sodaionline.paymentsms.retry"
    static let outbox = Outbox(file: URL.documentsDirectory.appending(path: "outbox.json"))
    static var address: String {
        get { UserDefaults.standard.string(forKey: "address") ?? "" }
        set { UserDefaults.standard.set(newValue, forKey: "address") }
    }

    /// Sends what is waiting; anything left is retried when iOS next allows it.
    static func flush() async -> String? {
        guard let server = ServerAddress(address) else { return "Open the app and paste the forwarder address" }
        let problem = await outbox.flush(to: server)
        if problem != nil {
            let r = BGAppRefreshTaskRequest(identifier: refreshID)
            r.earliestBeginDate = Date(timeIntervalSinceNow: 60)
            try? BGTaskScheduler.shared.submit(r)
        }
        return problem
    }
}

/// The action a Shortcuts "Message" automation runs. iOS lets no app read SMS itself.
struct SendPaymentSMS: AppIntent {
    static let title: LocalizedStringResource = "Send Payment SMS"
    static let description = IntentDescription("Sends a wallet's money-received SMS to the billing server.")
    static let openAppWhenRun = false
    static let authenticationPolicy = IntentAuthenticationPolicy.alwaysAllowed   // the phone is usually locked

    @Parameter(title: "Message") var message: String
    @Parameter(title: "Sender") var sender: String?

    static var parameterSummary: some ParameterSummary { Summary("Send \(\.$message) from \(\.$sender)") }

    func perform() async throws -> some IntentResult & ReturnsValue<String> {
        guard try await Shared.outbox.add(sender: sender ?? "", body: message) else { return .result(value: "nothing to send") }
        return .result(value: await Shared.flush() ?? "sent")
    }
}

struct PaymentShortcuts: AppShortcutsProvider {
    static var appShortcuts: [AppShortcut] {
        AppShortcut(intent: SendPaymentSMS(), phrases: ["Send payment SMS with \(.applicationName)"],
                    shortTitle: "Send Payment SMS", systemImageName: "message.badge.checkmark")
    }
}

@main
struct PaymentSMSApp: App {
    var body: some Scene {
        WindowGroup { ContentView() }
            .backgroundTask(.appRefresh(Shared.refreshID)) { _ = await Shared.flush() }
    }
}

struct ContentView: View {
    @Environment(\.scenePhase) private var phase
    @State private var address = Shared.address
    @State private var items: [SMSItem] = []
    @State private var status = ""
    @State private var busy = false

    var body: some View {
        NavigationStack {
            Form {
                Section("Status") {
                    Text(status).font(.headline)
                    Button("Send waiting SMS now") { run { await Shared.flush() ?? "Up to date" } }
                        .disabled(busy || !items.contains { $0.state == .waiting })
                }
                Section("SMS forwarder address (billing panel → Payments)") {
                    TextField("https://…/index.php?_route=api/payment-sms&token=…", text: $address, axis: .vertical)
                        .keyboardType(.URL).textInputAutocapitalization(.never).autocorrectionDisabled()
                    Button("Save and test", action: save).disabled(busy)
                }
                Section("Connect to Messages (once)") {
                    Text("""
                    1. Shortcuts → Automation → + → Message
                    2. Message Contains: Tk. Choose Run Immediately, then Next
                    3. New Blank Automation → add "Send Payment SMS"
                    4. Message: Shortcut Input, set to Content
                    5. Sender: Shortcut Input, set to Sender
                    """).font(.callout)
                    Button("Open Shortcuts") { UIApplication.shared.open(URL(string: "shortcuts://")!) }
                }
                Section("Recent payment SMS") {
                    if items.isEmpty { Text("None yet.").foregroundStyle(.secondary) }
                    ForEach(items) { i in
                        VStack(alignment: .leading, spacing: 4) {
                            Text("\(i.sender.isEmpty ? "Unknown sender" : i.sender) · \(describe(i))").font(.subheadline.bold())
                            Text(i.body).font(.footnote).textSelection(.enabled)
                            Text(i.receivedAt, format: .dateTime.day().month().hour().minute())
                                .font(.caption).foregroundStyle(.secondary)
                        }
                    }
                }
            }
            .navigationTitle("Payment SMS")
        }
        .onChange(of: phase, initial: true) { _, p in
            if p == .active {
                run { ServerAddress(Shared.address) == nil ? "Paste the forwarder address" : await Shared.flush() ?? "Ready" }
            }
        }
    }

    private func save() {
        guard let server = ServerAddress(address) else {
            status = "Copy the whole SMS forwarder address (https://…) from the Payments page"
            return
        }
        Shared.address = address.trimmingCharacters(in: .whitespacesAndNewlines)
        run {
            // Not a payment, so the server answers "ignored", which proves address and token.
            do {
                _ = try await postSMS(server, sender: "test", message: "connection test", session: .shared)
                return "Saved. The server accepted the connection."
            } catch { return "Saved, but the test failed: \(error.localizedDescription)" }
        }
    }

    private func run(_ work: @escaping () async -> String) {
        busy = true
        Task { @MainActor in
            status = await work()
            items = await Shared.outbox.items.reversed()
            busy = false
        }
    }

    private func describe(_ i: SMSItem) -> String {
        switch (i.state, i.result) {
        case (.waiting, let r): r.isEmpty ? "waiting" : "waiting: \(r)"
        case (.skipped, let r): "not sent: \(r)"
        case (_, "applied"): "customer recharged"
        case (_, "stored"): "needs approval on the Payments page"
        case (_, "duplicate"): "already received"
        case (_, "ignored"): "not incoming money"
        case (_, let r): r
        }
    }
}
