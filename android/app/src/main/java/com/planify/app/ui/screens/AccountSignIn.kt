package com.planify.app.ui.screens

import android.content.Intent
import android.net.Uri
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.material3.Button
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.unit.dp
import com.planify.app.LocalApiKeyStore
import com.planify.app.LocalHttpClient
import com.planify.app.data.model.InstanceProfile
import com.planify.app.data.network.MobileAuthService
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch

@Composable
fun AccountSignIn(instance: InstanceProfile) {
    val context = LocalContext.current
    val http = LocalHttpClient.current
    val store = LocalApiKeyStore.current
    val scope = rememberCoroutineScope()
    var job by remember(instance.id) { mutableStateOf<Job?>(null) }
    var busy by remember(instance.id) { mutableStateOf(false) }
    var error by remember(instance.id) { mutableStateOf<String?>(null) }
    val session = store.session(instance)

    DisposableEffect(instance.id) { onDispose { job?.cancel() } }

    Column(verticalArrangement = Arrangement.spacedBy(12.dp)) {
        Text(session?.user?.email ?: "Sign in to ${instance.displayName}", style = MaterialTheme.typography.titleMedium)
        Text("Use your Planify account, single sign-on, Google, or Apple when enabled on this server.")
        Button(enabled = !busy, onClick = {
            busy = true
            error = null
            job = scope.launch {
                try {
                    val service = MobileAuthService(http, store)
                    if (session != null) {
                        service.signOut(instance)
                    } else {
                        val (flow, verifier) = service.begin(instance)
                        context.startActivity(Intent(Intent.ACTION_VIEW, Uri.parse(flow.authorization_url)))
                        service.finish(flow, verifier, instance)
                    }
                } catch (cancelled: CancellationException) {
                    throw cancelled
                } catch (exception: Exception) {
                    error = exception.message ?: "Sign-in failed. Please try again."
                } finally {
                    busy = false
                }
            }
        }) {
            Text(if (session != null) "Sign Out / Switch Account" else if (busy) "Waiting for browser..." else "Sign In")
        }
        if (busy) {
            Text("Complete sign-in in your browser, then return here.")
            Button(onClick = { job?.cancel() }) { Text("Cancel") }
        }
        error?.let { Text(it, color = MaterialTheme.colorScheme.error) }
    }
}
