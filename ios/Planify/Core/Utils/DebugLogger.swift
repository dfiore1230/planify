
import Foundation
import OSLog
import Darwin

/// Lightweight wrapper around os.Logger that also mirrors messages to the Xcode console when running
/// in Debug builds. This ensures logs are still captured on device even when print statements are
/// stripped or suppressed.
enum DebugLogger {
    private static let subsystem = "com.planify.app"
    private static let generalLogger = Logger(subsystem: subsystem, category: "general")
    private static let networkLogger = Logger(subsystem: subsystem, category: "network")

    private static func mirrorToXcodeConsole(_ message: String) {
        #if DEBUG
        fputs("[Planify] \(message)\n", stderr)
        #endif
    }

    static func log(_ message: String) {
        mirrorToXcodeConsole(message)
        generalLogger.debug("\(message, privacy: .private)")
    }

    static func error(_ message: String) {
        mirrorToXcodeConsole(message)
        generalLogger.error("\(message, privacy: .private)")
    }

    static func network(_ message: String) {
        mirrorToXcodeConsole(message)
        networkLogger.debug("\(message, privacy: .private)")
    }
}
