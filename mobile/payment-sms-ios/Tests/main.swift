// Run: swiftc PaymentSMS/Core.swift Tests/main.swift -o build/coretest && build/coretest
import Foundation

final class Stub: URLProtocol {
    static var code = 200
    static var answer = #"{"success":true,"message":"applied"}"#
    static var bodies: [String] = []
    static var urls: [String] = []
    override class func canInit(with r: URLRequest) -> Bool { true }
    override class func canonicalRequest(for r: URLRequest) -> URLRequest { r }
    override func stopLoading() {}
    override func startLoading() {
        var d = Data(), b = [UInt8](repeating: 0, count: 4096)
        if let s = request.httpBodyStream {
            s.open()
            while case let n = s.read(&b, maxLength: 4096), n > 0 { d.append(contentsOf: b[0..<n]) }
        }
        Stub.bodies.append(String(decoding: d, as: UTF8.self))
        Stub.urls.append(request.url!.absoluteString)
        client?.urlProtocol(self, didReceive: HTTPURLResponse(url: request.url!, statusCode: Stub.code, httpVersion: nil, headerFields: nil)!, cacheStoragePolicy: .notAllowed)
        client?.urlProtocol(self, didLoad: Data(Stub.answer.utf8))
        client?.urlProtocolDidFinishLoading(self)
    }
}

var failed = 0
func check(_ name: String, _ ok: Bool) { print(ok ? "ok   " : "FAIL ", name); if !ok { failed += 1 } }

let good = "https://isp.example.com/index.php?_route=api/payment-sms&token=abc"
check("address accepted", ServerAddress(good)?.token == "abc")
check("http refused", ServerAddress(good.replacingOccurrences(of: "https", with: "http")) == nil)
check("no token refused", ServerAddress("https://isp.example.com/index.php?_route=api/payment-sms") == nil)
check("short code whole", WalletSMS.isWallet("16216") && !WalletSMS.isWallet("01716216000"))

let cfg = URLSessionConfiguration.ephemeral
cfg.protocolClasses = [Stub.self]
let file = FileManager.default.temporaryDirectory.appending(path: UUID().uuidString)
let box = Outbox(file: file, session: URLSession(configuration: cfg))
let server = ServerAddress(good)!
let sms = "You have received Tk 500.00 from 01711111111. Ref a+b&c. TrxID ABC1234567"

check("OTP not stored", try await box.add(sender: "bKash", body: "Your verification code is 123456") == false)
check("payment stored", try await box.add(sender: "bKash", body: sms))
check("same SMS once", try await box.add(sender: "bKash", body: sms + "\n") == false)
Stub.code = 500
check("server down reported", await box.flush(to: server) != nil)
check("kept after failure, also on disk", await Outbox(file: file).items.first?.state == .waiting)
Stub.code = 200
check("sent on retry", await box.flush(to: server) == nil)
check("marked applied", await box.items.first?.result == "applied")
check("fields encoded", Stub.bodies.last!.hasPrefix("token=abc&from=bKash&message=You%20have") && Stub.bodies.last!.contains("a%2Bb%26c"))
check("token not in URL", !Stub.urls.last!.contains("abc"))
let n = Stub.bodies.count
_ = try await box.add(sender: "+8801799999999", body: sms)
_ = await box.flush(to: server)
check("ordinary number not sent", Stub.bodies.count == n)
_ = try await box.add(sender: "", body: sms)
_ = await box.flush(to: server)
check("missing sender is sent for approval", Stub.bodies.count == n + 1)
Stub.answer = "<html>login</html>"
_ = try await box.add(sender: "NAGAD", body: "Money Received. TxnID: 7ABC1234")
check("captive page is not success", await box.flush(to: server) != nil)
try? FileManager.default.removeItem(at: file)
print(failed == 0 ? "\nAll passed" : "\n\(failed) FAILED")
exit(failed == 0 ? 0 : 1)
