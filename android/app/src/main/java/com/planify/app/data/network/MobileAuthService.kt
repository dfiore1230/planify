package com.planify.app.data.network

import com.planify.app.data.model.InstanceProfile
import com.planify.app.data.storage.ApiKeyStore
import java.net.URI
import java.security.MessageDigest
import java.security.SecureRandom
import java.time.Instant
import java.util.Base64
import kotlinx.coroutines.delay
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.ensureActive
import kotlinx.serialization.Serializable

@Serializable
data class MobileSession(val token: String, val expires_at: String, val user: MobileAccount)

@Serializable
data class MobileAccount(val email: String, val name: String)

@Serializable
data class MobilePermissions(
    val resources_view: Boolean,
    val resources_manage: Boolean,
    val tickets_scan: Boolean,
    val reports_view: Boolean = false
)

@Serializable
data class MobileAccountResponse(val permissions: MobilePermissions)

@Serializable
data class BrowserSignIn(val id: String, val authorization_url: String, val expires_in: Int)

@Serializable
private data class StartSignIn(
    val challenge: String,
    val device_name: String = "Planify for Android",
    val platform: String = "android"
)

@Serializable
private data class ExchangeSignIn(val id: String, val verifier: String)

class MobileAuthService(private val http: HttpClient, private val store: ApiKeyStore) {
    suspend fun begin(instance: InstanceProfile): Pair<BrowserSignIn, String> {
        val base = URI(instance.baseUrl)
        require(base.scheme == "https") { "Sign-in requires an HTTPS server." }
        val bytes = ByteArray(32).also { SecureRandom().nextBytes(it) }
        val encoder = Base64.getUrlEncoder().withoutPadding()
        val verifier = encoder.encodeToString(bytes)
        val challenge = encoder.encodeToString(MessageDigest.getInstance("SHA-256").digest(verifier.toByteArray()))
        val flow = http.request<BrowserSignIn>(
            "auth/mobile/start", HttpMethod.POST, body = StartSignIn(challenge), instance = instance)
        val authorization = URI(flow.authorization_url)
        require(authorization.scheme == "https" && authorization.host == base.host && authorization.port == base.port) {
            "Server returned an unsafe sign-in URL."
        }
        return Pair(flow, verifier)
    }

    suspend fun finish(flow: BrowserSignIn, verifier: String, instance: InstanceProfile) {
        val deadline = System.nanoTime() + flow.expires_in.coerceIn(0, 600) * 1_000_000_000L
        while (System.nanoTime() < deadline) {
            val (bytes, response) = http.requestRaw(
                "auth/mobile/exchange", HttpMethod.POST, body = ExchangeSignIn(flow.id, verifier), instance = instance)
            if (response.code == 202) {
                delay(3000)
                continue
            }
            val session = http.json.decodeFromString<MobileSession>(bytes.decodeToString())
            require(session.token.startsWith("pm_") && Instant.parse(session.expires_at).isAfter(Instant.now())) {
                "Server returned an invalid session."
            }
            currentCoroutineContext().ensureActive()
            store.saveSession(session, instance)
            return
        }
        throw IllegalStateException("Sign-in expired. Please try again.")
    }

    suspend fun signOut(instance: InstanceProfile) {
        try {
            http.requestVoid("auth/logout", HttpMethod.POST, instance = instance)
        } catch (_: ApiError.Unauthorized) {
            // An expired or revoked session needs only local cleanup.
        }
        store.clearSession(instance)
        store.clear(instance)
    }
}
