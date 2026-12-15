package com.planify.app.data.storage

import android.content.Context
import androidx.security.crypto.EncryptedSharedPreferences
import androidx.security.crypto.MasterKey
import com.planify.app.data.model.InstanceProfile
import com.planify.app.util.DebugLogger
import com.planify.app.data.network.MobileSession
import com.planify.app.data.network.RequestCredentials
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.serialization.encodeToString
import kotlinx.serialization.json.Json

class ApiKeyStore(context: Context) : RequestCredentials {
    private val revision = MutableStateFlow(0)
    val sessionRevision = revision.asStateFlow()
    private val prefs = run {
        val masterKey = MasterKey.Builder(context)
            .setKeyScheme(MasterKey.KeyScheme.AES256_GCM)
            .build()
        EncryptedSharedPreferences.create(
            context,
            "planify_api_keys",
            masterKey,
            EncryptedSharedPreferences.PrefKeyEncryptionScheme.AES256_SIV,
            EncryptedSharedPreferences.PrefValueEncryptionScheme.AES256_GCM
        )
    }

    fun save(apiKey: String, instance: InstanceProfile) {
        check(prefs.edit().putString(storageKey(instance), apiKey)
            .remove("mobile:" + storageKey(instance)).commit()) { "Could not securely save API key." }
        revision.value += 1
    }

    override fun load(instance: InstanceProfile): String? {
        return prefs.getString(storageKey(instance), null)
    }

    fun clear(instance: InstanceProfile) {
        prefs.edit().remove(storageKey(instance)).apply()
        revision.value += 1
    }

    override fun session(instance: InstanceProfile): MobileSession? {
        val stored = prefs.getString("mobile:" + storageKey(instance), null) ?: return null
        return Json.decodeFromString<MobileSession>(stored)
    }

    fun saveSession(session: MobileSession, instance: InstanceProfile) {
        check(prefs.edit().putString("mobile:" + storageKey(instance), Json.encodeToString(session))
            .remove(storageKey(instance)).commit()) { "Could not securely save sign-in." }
        revision.value += 1
    }

    override fun clearSession(instance: InstanceProfile) {
        check(prefs.edit().remove("mobile:" + storageKey(instance)).commit()) { "Could not remove saved sign-in." }
        revision.value += 1
    }

    private fun storageKey(instance: InstanceProfile): String = instance.baseUrl
}
