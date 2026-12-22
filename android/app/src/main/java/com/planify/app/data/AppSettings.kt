package com.planify.app.data

import com.planify.app.data.storage.SettingsStore
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import java.util.TimeZone

class AppSettings(private val store: SettingsStore) {
    private val timeZoneKey = "app_settings.time_zone_identifier"
    private val themeModeKey = "app_settings.theme_mode"
    private val eventLayoutKey = "app_settings.event_layout"
    private val startScreenKey = "app_settings.start_screen"
    private val appearancePresetKey = "app_settings.appearance_preset"

    private val _timeZoneIdentifier = MutableStateFlow(
        store.getString(timeZoneKey, TimeZone.getDefault().id)
    )
    val timeZoneIdentifier: StateFlow<String> = _timeZoneIdentifier.asStateFlow()

    private val _themeMode = MutableStateFlow(store.getString(themeModeKey, "system"))
    val themeMode: StateFlow<String> = _themeMode.asStateFlow()

    private val _eventLayout = MutableStateFlow(
        if (store.getString(eventLayoutKey, "compact") == "editorial") "editorial" else "compact"
    )
    val eventLayout: StateFlow<String> = _eventLayout.asStateFlow()

    private val _startScreen = MutableStateFlow(
        if (store.getString(startScreenKey, "events") == "today") "today" else "events"
    )
    val startScreen: StateFlow<String> = _startScreen.asStateFlow()

    private val _appearancePreset = MutableStateFlow(
        store.getString(appearancePresetKey, "standard").takeIf {
            it in setOf("standard", "canvas", "midnight", "studio")
        } ?: "standard"
    )
    val appearancePreset: StateFlow<String> = _appearancePreset.asStateFlow()

    var appearancePresetValue: String
        get() = _appearancePreset.value
        set(value) {
            require(value in setOf("standard", "canvas", "midnight", "studio"))
            _appearancePreset.value = value
            store.putString(appearancePresetKey, value)
        }

    var eventLayoutValue: String
        get() = _eventLayout.value
        set(value) {
            val normalized = if (value == "editorial") "editorial" else "compact"
            _eventLayout.value = normalized
            store.putString(eventLayoutKey, normalized)
        }

    var startScreenValue: String
        get() = _startScreen.value
        set(value) {
            val normalized = if (value == "today") "today" else "events"
            _startScreen.value = normalized
            store.putString(startScreenKey, normalized)
        }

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
