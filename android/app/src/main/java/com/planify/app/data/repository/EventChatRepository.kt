package com.planify.app.data.repository

import com.planify.app.data.model.EventChatMessage
import com.planify.app.data.model.InstanceProfile
import com.planify.app.data.network.HttpClient
import com.planify.app.data.network.HttpMethod
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.booleanOrNull

class EventChatRepository(private val httpClient: HttpClient) {
    private val json = Json { ignoreUnknownKeys = true; isLenient = true }

    suspend fun list(eventId: String, sinceId: Int, instance: InstanceProfile): Pair<List<EventChatMessage>, Int> {
        val (bytes, _) = httpClient.requestRaw(
            path = "/api/events/$eventId/chat",
            method = HttpMethod.GET,
            query = mapOf("since_id" to sinceId.toString()),
            body = null,
            instance = instance,
            additionalHeaders = null
        )
        val root = json.parseToJsonElement(bytes.decodeToString()).jsonObject
        val messages = root["data"]?.jsonArray?.map { element ->
            val item = element.jsonObject
            val author = item["author"]?.jsonObject
            EventChatMessage(
                id = item["id"]?.jsonPrimitive?.toString()?.toIntOrNull() ?: 0,
                body = item["body"]?.jsonPrimitive?.content,
                imageUrl = item["image_url"]?.jsonPrimitive?.content,
                createdAt = item["created_at"]?.jsonPrimitive?.content,
                authorId = author?.get("id")?.jsonPrimitive?.content,
                authorName = author?.get("name")?.jsonPrimitive?.content,
                canDelete = item["can_delete"]?.jsonPrimitive?.booleanOrNull ?: false
            )
        }.orEmpty()
        val latestId = root["meta"]?.jsonObject?.get("latest_id")?.jsonPrimitive?.toString()?.toIntOrNull()
            ?: sinceId
        return messages to latestId
    }

    suspend fun post(eventId: String, body: String?, imageUrl: String?, instance: InstanceProfile) {
        val payload = JsonObject(
            buildMap {
                body?.takeIf { it.isNotBlank() }?.let { put("body", kotlinx.serialization.json.JsonPrimitive(it)) }
                imageUrl?.takeIf { it.isNotBlank() }?.let { put("image_url", kotlinx.serialization.json.JsonPrimitive(it)) }
            }
        )
        httpClient.request<JsonObject>(
            path = "/api/events/$eventId/chat",
            method = HttpMethod.POST,
            query = null,
            body = payload.toString(),
            instance = instance,
            additionalHeaders = null
        )
    }

    suspend fun report(eventId: String, messageId: Int, reason: String?, instance: InstanceProfile) {
        httpClient.request<JsonObject>(
            path = "/api/events/$eventId/chat/$messageId/report",
            method = HttpMethod.POST,
            query = null,
            body = JsonObject(buildMap {
                reason?.takeIf { it.isNotBlank() }?.let {
                    put("reason", kotlinx.serialization.json.JsonPrimitive(it))
                }
            }).toString(),
            instance = instance,
            additionalHeaders = null
        )
    }

    suspend fun delete(eventId: String, messageId: Int, instance: InstanceProfile) {
        httpClient.requestVoid(
            path = "/api/events/$eventId/chat/$messageId",
            method = HttpMethod.DELETE,
            query = null,
            body = null,
            instance = instance,
            additionalHeaders = null
        )
    }
}
