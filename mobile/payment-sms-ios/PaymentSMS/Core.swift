import Foundation

/// Decides which messages leave the phone, by the same rules as the Android app.
enum WalletSMS {
    private static let names = ["bkash", "nagad", "rocket", "upay"]

    /// Wallet OTPs have no transaction ID, so they are never sent.
    static func hasTrxID(_ text: String) -> Bool {
        text.range(of: #"(trx|txn|transaction)\s*id"#, options: [.regularExpression, .caseInsensitive]) != nil
    }

    /// A short code must match whole, or phone numbers containing it would pass.
    static func isWallet(_ sender: String) -> Bool {
        let s = sender.lowercased()
        return s == "16216" || names.contains { s.contains($0) }
    }
}

/// Server address and token, from the address pasted out of the Payments page.
struct ServerAddress {
    let endpoint: URL   // without the token, which goes in the body to stay out of access logs
    let token: String

    init?(_ text: String) {
        guard var c = URLComponents(string: text.trimmingCharacters(in: .whitespacesAndNewlines)),
              c.scheme?.lowercased() == "https", c.host?.isEmpty == false,
              c.queryItems?.first(where: { $0.name == "_route" })?.value == "api/payment-sms",
              let token = c.queryItems?.first(where: { $0.name == "token" })?.value, !token.isEmpty
        else { return nil }
        c.queryItems = [URLQueryItem(name: "_route", value: "api/payment-sms")]
        c.fragment = nil
        guard let url = c.url else { return nil }
        endpoint = url
        self.token = token
    }
}

struct SendError: LocalizedError {
    let message: String
    var stopsAll = false
    var errorDescription: String? { message }
}

private final class NoRedirect: NSObject, URLSessionTaskDelegate {
    func urlSession(_ s: URLSession, task: URLSessionTask, willPerformHTTPRedirection r: HTTPURLResponse,
                    newRequest: URLRequest, completionHandler: @escaping (URLRequest?) -> Void) {
        completionHandler(nil)
    }
}

/// Returns the server's word for it: applied, stored, duplicate or ignored.
/// Sending the same SMS twice is safe: the server keeps one row per TrxID.
func postSMS(_ server: ServerAddress, sender: String, message: String, session: URLSession) async throws -> String {
    var r = URLRequest(url: server.endpoint, timeoutInterval: 25)   // iOS gives a background action about 30 s
    r.httpMethod = "POST"
    r.setValue("application/x-www-form-urlencoded; charset=utf-8", forHTTPHeaderField: "Content-Type")
    let safe = CharacterSet(charactersIn: "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~")
    r.httpBody = [("token", server.token), ("from", sender), ("message", message)]
        .map { "\($0.0)=\($0.1.addingPercentEncoding(withAllowedCharacters: safe) ?? "")" }
        .joined(separator: "&").data(using: .utf8)

    let data: Data, response: URLResponse
    do {
        (data, response) = try await session.data(for: r, delegate: NoRedirect())
    } catch {
        throw SendError(message: error.localizedDescription, stopsAll: true)
    }
    let code = (response as? HTTPURLResponse)?.statusCode ?? 0
    if code == 403 { throw SendError(message: "Server refused the token - paste the address again", stopsAll: true) }
    if code != 200 { throw SendError(message: "Server answered HTTP \(code)") }
    guard let json = try? JSONSerialization.jsonObject(with: data) as? [String: Any], let ok = json["success"] as? Bool else {
        throw SendError(message: "Unexpected answer - is this the billing server?")
    }
    let word = json["message"] as? String ?? ""
    if !ok { throw SendError(message: "Server: \(word)") }
    return word
}

struct SMSItem: Codable, Identifiable {
    enum State: String, Codable { case waiting, sent, skipped }
    var id = UUID()
    var sender: String
    var body: String
    var receivedAt = Date()
    var state = State.waiting
    var result = ""
}

/// Every payment SMS handed over by Shortcuts, kept until the server has confirmed it.
actor Outbox {
    private let file: URL
    private let session: URLSession
    private(set) var items: [SMSItem]
    private var sending = false

    init(file: URL, session: URLSession = .shared) {
        self.file = file
        self.session = session
        items = (try? JSONDecoder().decode([SMSItem].self, from: Data(contentsOf: file))) ?? []
    }

    /// Returns false for a message that is not a payment or is already here.
    @discardableResult
    func add(sender: String, body: String) throws -> Bool {
        let sender = sender.trimmingCharacters(in: .whitespacesAndNewlines)
        let body = body.trimmingCharacters(in: .whitespacesAndNewlines)
        guard WalletSMS.hasTrxID(body), !items.contains(where: { $0.sender == sender && $0.body == body }) else { return false }
        var item = SMSItem(sender: sender, body: body)
        // No sender from Shortcuts: send it anyway, the server holds it for approval.
        if !sender.isEmpty && !WalletSMS.isWallet(sender) {
            item.state = .skipped
            item.result = "sender is not a wallet"
        }
        items.append(item)
        let old = items.filter { $0.state != .waiting }.dropLast(200).map(\.id)
        items.removeAll { old.contains($0.id) }
        try save()
        return true
    }

    /// Sends what is waiting. Returns the last problem, or nil when all went out.
    func flush(to server: ServerAddress) async -> String? {
        if sending { return nil }
        sending = true
        defer { sending = false }
        var problem: String?
        var tried = Set<UUID>()
        // Looked up afresh each round: another SMS may be added while one is being sent.
        while let next = items.first(where: { $0.state == .waiting && !tried.contains($0.id) }) {
            tried.insert(next.id)
            var state = SMSItem.State.waiting, result: String, stop = false
            do {
                result = try await postSMS(server, sender: next.sender, message: next.body, session: session)
                state = .sent
            } catch {
                result = error.localizedDescription
                problem = result
                stop = (error as? SendError)?.stopsAll ?? true
            }
            if let i = items.firstIndex(where: { $0.id == next.id }) {
                items[i].state = state
                items[i].result = result
            }
            try? save()
            if stop { break }
        }
        return problem
    }

    private func save() throws {
        try JSONEncoder().encode(items).write(to: file, options: .atomic)
    }
}
