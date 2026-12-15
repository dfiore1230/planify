package com.planify.app.data.network

import com.planify.app.data.model.InstanceProfile
import kotlinx.coroutines.runBlocking
import kotlinx.serialization.SerializationException
import kotlinx.serialization.decodeFromString
import okhttp3.OkHttpClient
import okhttp3.Protocol
import okhttp3.Response
import okhttp3.ResponseBody.Companion.toResponseBody
import org.junit.Assert.*
import org.junit.Test

class MobileAuthenticationTest {
    private val instance = InstanceProfile(id = "test", displayName = "Test", baseUrl = "https://example.test/api")

    private class Credentials : RequestCredentials {
        var saved: MobileSession? = MobileSession("pm_device", "2099-01-01T00:00:00Z", MobileAccount("test@example.test", "Test"))
        var cleared = false
        override fun load(instance: InstanceProfile) = "legacy-key"
        override fun session(instance: InstanceProfile) = saved
        override fun clearSession(instance: InstanceProfile) { saved = null; cleared = true }
    }

    private fun client(credentials: Credentials, status: Int = 200, inspect: (okhttp3.Request) -> Unit): HttpClient {
        val transport = OkHttpClient.Builder().addInterceptor { chain ->
            inspect(chain.request())
            Response.Builder().request(chain.request()).protocol(Protocol.HTTP_1_1).code(status)
                .message("Test response").body("{}".toResponseBody()).build()
        }.build()
        return HttpClient(credentials, transport, networkLog = {})
    }

    @Test
    fun accountPermissionsRequireAllServerFields() {
        val json = client(Credentials()) {}.json
        val account = json.decodeFromString<MobileAccountResponse>(
            """{"permissions":{"resources_view":false,"resources_manage":false,"tickets_scan":true}}"""
        )
        assertFalse(account.permissions.resources_view)
        assertFalse(account.permissions.resources_manage)
        assertTrue(account.permissions.tickets_scan)
        try {
            json.decodeFromString<MobileAccountResponse>("""{"user":{"name":"Old server"}}""")
            fail("Missing permissions must fail")
        } catch (_: SerializationException) {
            // Older servers cannot safely determine navigation permissions.
        }
    }

    @Test
    fun mobileSessionOverridesLegacyKeyAndLogoutHasBody() = runBlocking {
        val http = client(Credentials()) {
            assertEquals("Bearer pm_device", it.header("Authorization"))
            assertNull(it.header("X-API-Key"))
            assertNotNull(it.body)
        }
        http.requestVoid("auth/logout", HttpMethod.POST, instance = instance)
    }

    @Test
    fun bootstrapSendsNoExistingCredentials() = runBlocking {
        val http = client(Credentials()) {
            assertNull(it.header("Authorization"))
            assertNull(it.header("X-API-Key"))
        }
        http.requestVoid("auth/mobile/start", HttpMethod.POST, instance = instance)
    }

    @Test
    fun unauthorizedClearsDeviceSession() = runBlocking {
        val credentials = Credentials()
        val http = client(credentials, 401) {}
        try {
            http.requestVoid("auth/me", HttpMethod.GET, instance = instance)
            fail("Expected unauthorized")
        } catch (_: ApiError.Unauthorized) {
            assertTrue(credentials.cleared)
        }
    }

    @Test
    fun staleUnauthorizedDoesNotClearSwitchedAccount() = runBlocking {
        val credentials = Credentials()
        val replacement = credentials.saved!!.copy(token = "pm_replacement")
        val http = client(credentials, 401) { credentials.saved = replacement }
        try {
            http.requestVoid("auth/me", HttpMethod.GET, instance = instance)
            fail("Expected unauthorized")
        } catch (_: ApiError.Unauthorized) {
            assertEquals(replacement, credentials.saved)
            assertFalse(credentials.cleared)
        }
    }
}
