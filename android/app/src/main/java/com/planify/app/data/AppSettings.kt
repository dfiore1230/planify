package com.planify.app.data

import com.planify.app.data.storage.SettingsStore
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import java.util.TimeZone

class AppSettings(private val store: SettingsStore) {
    private val timeZoneKey = "app_settings.time_zone_identifier"
    private val themeModeKey = "app_settings.theme_mode"

    private val _timeZoneIdentifier = MutableStateFlow(
        store.getString(timeZoneKey, TimeZone.getDefault().id)
    )
    val timeZoneIdentifier: StateFlow<String> = _timeZoneIdentifier.asStateFlow()

    private val _themeMode = MutableStateFlow(store.getString(themeModeKey, "system"))
    val themeMode: StateFlow<String> = _themeMode.asStateFlow()

    var themeModeValue: String
        get() = _themeMode.value
        set(value) {
            val normalized = if (value in setOf("light", "dark", "system")) value else "system"
            _themeMode.value = normalized
            store.putString(themeModeKey, normalized)
        }

    var timeZoneId: String
        get() = _timeZoneIdentifier.value
        set(value) {
            _timeZoneIdentifier.value = value
            store.putString(timeZoneKey, value)
        }

    fun resetTimeZoneToCurrent() {
        timeZoneId = TimeZone.getDefault().id
    }

    fun timeZone(): TimeZone = TimeZone.getTimeZone(timeZoneId)
}
