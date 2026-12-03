---
title: REST API Overview
---

AtroCore is an **API-centric** application where the frontend communicates with the backend exclusively via REST API requests. Our REST API is built on **OpenAPI (Swagger)**, allowing you to [automatically generate a client](https://openapi-generator.tech/docs/generators/) in the programming language of your choice.

Every action you perform in the UI can be replicated through an API request. A good way to learn how the API works is to monitor the **network tab** in your browser's developer console (`F12`).

All API requests must include the header `Content-Type: application/json`. Requests with a body and any other content type are rejected with `415 Unsupported Media Type`; the OAuth endpoints take form-encoded parameters, see [Authentication](#authentication). The base path for all API requests is `/api/`.

!!! **Best Practice**: We recommend creating a separate API user with a specific role and limited permissions for all API calls.

## API Documentation

The REST API documentation is automatically generated for each AtroCore project based on its configurations and installed modules. You can access it at `https://ATROCORE_INSTANCE_URL/apidocs/`. The OpenAPI schema itself is available at `https://ATROCORE_INSTANCE_URL/apidocs/openapi.json`.

The OpenAPI schema is always protected by HTTP Basic authentication with its own credentials, independent of AtroCore users; the browser asks for them when the documentation page loads the schema. Set them in `Administration / Authentication / Settings`, panel **API Documentation**. The schema is not accessible until both username and password are set. The password is stored as a hash and cannot be read back.

To call the routes from Swagger, click **Authorize** and enter the client ID and the client secret of an [OAuth client](#integrations-client-credentials) with the **Client Credentials** grant: Swagger requests the access token itself.

## Authentication

AtroCore is an OAuth 2.0 authorization server. The API accepts OAuth access tokens in the `Authorization` header:

```http request
GET /api/metadata HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer *******************
Accept: application/json
```

Every application that calls the API is registered as an [OAuth client](../../01.atrocore/03.administration/14.access-management/06.oauth-clients/index.md) in `Administration / Authentication / OAuth Clients`. An access token acts with the permissions of its user.

| Endpoint | Purpose |
| --- | --- |
| `/oauth/authorize` | Authorization endpoint: the page the application sends the user to (authorization code grant). |
| `POST /api/oauth/token` | Token endpoint: issues access tokens and refresh tokens. |
| `POST /api/oauth/revoke` | Revokes an access token or a refresh token ([RFC 7009](https://datatracker.ietf.org/doc/html/rfc7009)). |

The token and revocation endpoints take the parameters form-encoded (`Content-Type: application/x-www-form-urlencoded`). A confidential client authenticates with its client ID and secret, either in the request body (`client_id`, `client_secret`) or by HTTP Basic authentication.

| Token | Lifetime |
| --- | --- |
| Access token | **Access Token Lifetime** of the OAuth client, 60 minutes by default |
| Refresh token | **Refresh Token Lifetime** of the OAuth client, 3 days by default |
| Authorization code | 10 minutes |

The lifetimes of the tokens are settings of each OAuth client (see [OAuth Clients](../../01.atrocore/03.administration/14.access-management/06.oauth-clients/index.md)).

> The AtroCore UI does not keep tokens in the browser: the server holds them and the browser has only an `HttpOnly` session cookie. See [Session Cookie](../../09.installation-and-maintenance/02.security-guidance/index.md#session-cookie).

### Integrations: Client Credentials

An integration that works without a user signing in, e.g. a synchronization script or another system, uses the **Client Credentials** grant.

1. Create an OAuth client with **Confidential** and **Client Credentials** enabled, and select the **User** the integration acts as. Give this user a role with only the permissions the integration needs.
2. Click **Generate Secret** and copy the secret: it is shown only once.
3. Request an access token:

```http request
POST /api/oauth/token HTTP/1.1
Host: demo.atropim.com
Content-Type: application/x-www-form-urlencoded

grant_type=client_credentials&client_id=CLIENT_ID&client_secret=CLIENT_SECRET
```

```json
{
    "token_type": "Bearer",
    "expires_in": 3600,
    "access_token": "*******************"
}
```

4. Send the token in the `Authorization: Bearer` header. When the API answers `401 Unauthorized`, the token has expired: request a new one.

### Applications: Authorization Code with PKCE

An application that acts on behalf of a user, e.g. a web or mobile application or a tool like Postman, uses the **Authorization Code** grant. The user logs in to AtroCore and allows the access; the application never sees the password.

1. Create an OAuth client with **Authorization Code** enabled and enter its **Redirect URIs**. Enable **Confidential** for an application with a server that keeps the client secret; leave it disabled for a browser or mobile application. Enable **Refresh Token** to let the application renew the access token without a new login.
2. Send the user to the authorization endpoint. PKCE with the `S256` method is required from every client:

```
https://demo.atropim.com/oauth/authorize?response_type=code&client_id=CLIENT_ID&redirect_uri=REDIRECT_URI&state=STATE&code_challenge=CODE_CHALLENGE&code_challenge_method=S256
```

The `redirect_uri` must match one of the **Redirect URIs** of the client exactly. The user logs in on the AtroCore login form and, when **Consent Required** is enabled, allows the access. AtroCore then redirects to the `redirect_uri` with the authorization code and the `state`, or with an `error`.

3. Exchange the code for the tokens:

```http request
POST /api/oauth/token HTTP/1.1
Host: demo.atropim.com
Content-Type: application/x-www-form-urlencoded

grant_type=authorization_code&code=CODE&redirect_uri=REDIRECT_URI&code_verifier=CODE_VERIFIER&client_id=CLIENT_ID&client_secret=CLIENT_SECRET
```

A public client sends no `client_secret`. The response contains the `access_token` and, with **Refresh Token** enabled, the `refresh_token`.

4. Renew the access token with the refresh token:

```http request
POST /api/oauth/token HTTP/1.1
Host: demo.atropim.com
Content-Type: application/x-www-form-urlencoded

grant_type=refresh_token&refresh_token=REFRESH_TOKEN&client_id=CLIENT_ID&client_secret=CLIENT_SECRET
```

Every refresh returns a new refresh token, the previous one stops working.

A browser application calls the API directly from the origins of the **Redirect URIs** of its public client: AtroCore allows them by CORS.

### Revoking Tokens

An application revokes a token it no longer needs, e.g. on logout:

```http request
POST /api/oauth/revoke HTTP/1.1
Host: demo.atropim.com
Content-Type: application/x-www-form-urlencoded

token=REFRESH_TOKEN&client_id=CLIENT_ID&client_secret=CLIENT_SECRET
```

Revoking a refresh token also revokes its access token. Generating a new secret, deactivating or deleting the client revokes all tokens issued to it.

## Retrieving records list
When retrieving a list of records from the API, you can control the data returned using several query parameters. These parameters are combined in the URL to build complex queries for selecting, paginating, and filtering data.

-----

###  Selecting Specific Fields

To retrieve only the fields you need, use the `select` parameter with a comma-separated list of field names. This helps reduce the payload size and improves performance.

```http request
GET /api/Product?select=id,name,isActive HTTP/1.1
Host: demo.atropim.com
Accept: application/json
Authorization: Bearer ***************
```

> **Note:** The API may still return some additional fields, even if they aren't included in your `select` list. These are typically mandatory fields required by the backend or automatically included virtual fields.

> **Note:** To select a link field, name its attributes: `<field>Id` and `<field>Name` for a link field, `<field>Ids` and `<field>Names` for a multiple link field. Naming the field itself (`select=id,<field>`) returns nothing for it. The full linked records are requested with the [`linkedRecords`](#full-records-of-linked-fields-the-linkedrecords-group) meta group.

-----

###  Pagination

You can paginate through large record sets using the `offset` and `maxSize` parameters.

* **`offset`**: Specifies the number of records to skip from the beginning of the list.
* **`maxSize`**: Defines the maximum number of records to return in a single response.

<!-- end list -->

```http request
GET /api/Product?select=id,name,isActive&offset=0&maxSize=2 HTTP/1.1
Host: demo.atropim.com
Accept: application/json
Authorization: Bearer ***************
```

-----

###  Ordering

To sort the records, use the `sortBy` and `asc` parameters.

* **`sortBy`**: The name of the field to sort by.
* **`asc`**: A boolean value (`true` or `false`) to specify the sort order. `true` for ascending, `false` for descending.

<!-- end list -->

```http
GET /api/Product?select=id,name,isActive&offset=0&maxSize=2&sortBy=name&asc=false HTTP/1.1
Host: demo.atropim.com
Accept: application/json
Authorization: Bearer ***************
```

A relation with a manual order returns its records in this order when `sortBy` is not given, and the order is changed
via `PATCH /api/entityRelationSortOrder`. See [Sorting Linked Records](../02.understanding-atrocore/05.entities/index.md#sorting-linked-records).

-----

###  Filtering with the `where` Parameter

To filter records, use the **`where`** query parameter. This parameter uses an **array notation** to define a set of conditions. Each condition is an object with the following keys:

* **`attribute`**: The ID of the field or attribute you want to query.
* **`type`**: The operator to use for the comparison (e.g., `equals`, `like`, `isNull`).
* **`value`**: The value to compare against. This is omitted for operators that do not require a value (e.g., `isNull`).
* **`isAttribute`**: (Optional) Set to `true` if you are querying an attribute instead of a standard field.

**Example Request:**

```http
GET /api/Product?where[0][attribute]=name&where[0][type]=like&where[0][value]=%test%&where[0][isAttribute]=false HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ****************
```

This request filters the `Product` records to find those where the `name` field contains the string `test`.

#### Backend Representation

This array notation is a web-friendly way of representing a structured backend array. For example, the query above corresponds to the following PHP array:

```php
$where = [
    [
        "attribute" => 'name',
        "type" => 'like',
        "value" => '%test%',
        "isAttribute" => false
    ]
];
```

> For more complex queries and a full list of supported operators, consult the [Advanced data querying](../02.understanding-atrocore/10.select-manager/index.md) section in the documentation.
> The array structures detailed there must be converted into the URL query string array notation for use in API requests.

-----

###  Fields of Subtypes

The list of an entity with [subtypes](../../01.atrocore/03.administration/11.entity-management/01.entity-types/index.md#subtype) returns the fields of its subtypes too. Sibling subtypes may have fields with the same name, so a field of a subtype is named after its subtype: `<Subtype>_<field>`, e.g. `ConnectionTypeSmtp_smtpServer`.

* **`subtypeFields`**: A comma-separated list of the fields of the subtypes. Each record gets the requested fields of its own subtype in `_meta.subtypeFields`, a record of another subtype gets nothing. The values are part of the meta, so the request has to ask for it with the [`With-Meta`](#the-with-meta-header) header or the `subtypeFields` group of the [`With-Meta-Groups`](#the-with-meta-groups-header) header.
* **`sortBy`** and **`where`** take the same names.

```http
GET /api/Connection?select=id,name,type&subtypeFields=ConnectionTypeSmtp_smtpServer,ConnectionTypeSmtp_smtpPort,ConnectionTypeFtp_host&sortBy=ConnectionTypeSmtp_smtpServer&asc=true&where[0][attribute]=ConnectionTypeSmtp_smtpPort&where[0][type]=equals&where[0][value]=587 HTTP/1.1
Host: demo.atropim.com
Accept: application/json
Authorization: Bearer ***************
With-Meta: true
```

```json
{
  "total": 1,
  "list": [
    {
      "id": "019a7e2c-6f1d-7a3b-9c4e-2b8d5f0a1c37",
      "name": "Mail Server",
      "type": "smtp",
      "_meta": {
        "subtypeFields": {
          "ConnectionTypeSmtp_smtpServer": "smtp.example.com",
          "ConnectionTypeSmtp_smtpPort": 587
        }
      }
    }
  ]
}
```

A condition on a field of a subtype matches the records of this subtype only, `isNull` and `notEquals` included. A link field of a subtype is returned as `<Subtype>_<field>Id` and `<Subtype>_<field>Name`.

The fields stored in the table of the subtype are supported. Multiple link fields and passwords are not. A name without the prefix of a subtype stands for the field in every subtype that defines it. The field is returned under its own name in `_meta.subtypeFields` of each record, taken from the subtype of the record, and a record of a subtype that does not define it gets nothing for it. Fields of the supertype are ignored, as they are always returned.

Both forms work for the entities with subtype fields. The records of the entities of type `ReferenceData`, e.g. `Entity` and `EntityField`, are not stored in tables, so for them only the names without a prefix are supported, and `where` and `sortBy` are not.

```http
GET /api/EntityField?where[0][attribute]=entityId&where[0][type]=equals&where[0][value]=Product&subtypeFields=conditionalRequired,conditionalReadOnly HTTP/1.1
With-Meta: true
```

```json
{
  "total": 1,
  "list": [
    {
      "id": "Product_name",
      "code": "name",
      "type": "varchar",
      "_meta": {
        "subtypeFields": {
          "conditionalRequired": null,
          "conditionalReadOnly": null
        }
      }
    }
  ]
}
```

## Advanced API Features

This section provides details on non-standard API requests for common tasks like bulk operations and file uploads.

-----

### Bulk Create and Update

To perform bulk create and bulk update operations, use the `upsert` endpoint. This action is **idempotent**: it attempts to find existing entities by their ID or unique fields. If an entity is found, it's updated; otherwise, a new one is created.

There are two variants:

| Endpoint | Behaviour |
|---|---|
| `POST /api/upsert` | Processes synchronously and returns results immediately. |
| `POST /api/upsertAsync` | Schedules a background job and returns the job ID immediately. |

**Endpoint:**

```
POST https://ATROCORE_INSTANCE_URL/api/upsert
```

**Request Body:**

A JSON array of objects. Each object must specify the `entity` type and the `payload` containing the data to be processed.

```json
[
  {
    "entity": "Product",
    "payload": {
      "name": "Apple iPhone 15",
      "sku": "iphone15"
    }
  },
  {
    "entity": "Product",
    "payload": {
      "id": "2348924928743",
      "name": "Apple iPhone 15 Pro Max"
    }
  }
]
```

**Response (`POST /api/upsert`):**

Returns a JSON array with one result object per input item:

```json
[
  {
    "status": "Created",
    "stored": true,
    "entity": { "id": "...", "name": "Apple iPhone 15", "sku": "iphone15" }
  },
  {
    "status": "Updated",
    "stored": true,
    "entity": { "id": "2348924928743", "name": "Apple iPhone 15 Pro Max" }
  }
]
```

Possible `status` values: `Created`, `Updated`, `NotModified`, `Failed`. On `Failed`, a `message` field is included instead of `entity`.

**Response (`POST /api/upsertAsync`):**

```json
{
  "jobId": "a1b2c3d4e5f6"
}
```

**Entity lookup priority:**

1. By `id` — if provided in the payload.
2. By unique fields — fields marked as `unique: true` in the entity definition.
3. By unique indexes — if all fields of a unique index are present in the payload.

A record of a [subtype](#fields-of-subtypes) is looked up by the ID and the unique fields of its supertype, then by the unique fields of the subtype. A record of another subtype found by them is not updated: its result is `Failed`.

```json
[
    {
        "entity": "ConnectionTypeSmtp",
        "payload": {
            "id": "019a5c2e-7f41-7d3b-9c11-2b8f4e6a0d03",
            "smtpPort": 587
        }
    }
]
```

```json
[
    {
        "status": "Failed",
        "stored": false,
        "code": 400,
        "message": "The record '019a5c2e-7f41-7d3b-9c11-2b8f4e6a0d03' has the type 'ftp', so it cannot be stored via this entity."
    }
]
```

### Mass Update

`PATCH /api/entityMassUpdate` applies the same values to the records with the given IDs. `updated` counts the records actually changed: the records that already have the values and the failed ones are not counted.

```http
PATCH /api/entityMassUpdate HTTP/1.1
Content-Type: application/json

{
    "entityName": "Connection",
    "ids": ["019a5c2e-7f41-7d3b-9c11-2b8f4e6a0d01", "019a5c2e-7f41-7d3b-9c11-2b8f4e6a0d02"],
    "values": {
        "name": "Mail server",
        "ConnectionTypeSmtp_smtpPort": 587
    }
}
```

```json
{
    "updated": 1,
    "errors": []
}
```

A record of an entity with [subtypes](#fields-of-subtypes) is updated via its subtype. It gets the fields of the supertype and the fields of its own subtype, named `<Subtype>_<field>`; the fields of the other subtypes are left out. In the example above an SMTP connection gets `name` and `smtpPort`, a connection of another type gets `name` only.

A subtype is mass updated as any other entity, with its own field names:

```http
PATCH /api/entityMassUpdate HTTP/1.1
Content-Type: application/json

{
    "entityName": "ConnectionTypeSmtp",
    "ids": ["019a5c2e-7f41-7d3b-9c11-2b8f4e6a0d01"],
    "values": {
        "name": "Mail server",
        "smtpPort": 587
    }
}
```

### Performance: Bulk vs. Single-Record Operations

Bulk endpoints (`POST /api/upsert`, mass update via `POST /api/entityMassUpdate`) are significantly faster per record than calling the standard single-record endpoints (`POST /{Entity}`, `PATCH /{Entity}/{id}`) in a loop.

**Why bulk operations are faster:**

Single-record endpoints perform full entity preparation after every save:
- Loading EAV attribute values
- Loading link/relation fields
- Loading follower data and file previews
- Applying ACL metadata headers
- Running `prepareEntityForOutput` transformations

This preparation is necessary because the endpoint returns a fully hydrated entity in the response.

Bulk endpoints skip all of this. They do not return full entity data — only a lightweight result per record (`status` + `id`). The saved preparation work accumulates quickly at scale.

**Guidance:**

| Use case | Recommended endpoint |
|---|---|
| Data integration, imports, batch updates | `POST /api/upsert`, `POST /api/upsertAsync`, or `POST /api/entityMassUpdate` |
| Single record create/update where full response is needed | `POST /{Entity}` / `PATCH /{Entity}/{id}` |

For large datasets (hundreds to thousands of records), always prefer the bulk endpoints to avoid per-record overhead.

### Creating Linked Entity Records During Create/Update

The system supports simplified creation and linking of related entities during `create` and `update` operations of a main entity.

Instead of providing a foreign key (`<entity>Id`), you may provide:

-   A single object (for single-link fields)
-   An array of objects (for multi-link fields)

The system will:

1.  Attempt to find an existing related record using provided field
    values.
2.  If found --- link it.
3.  If not found --- create it.
4.  Link the resulting record to the main entity.

> It is a first-level "find-or-create and link" mechanism.

------------------------------------------------------------------------

#### Standard Behavior (Using ID)

``` http
POST /api/Product
```

``` json
{
  "name": "Iphone",
  "brandId": "some-id"
}
```

-   The related record must already exist.
-   If the ID does not exist --- the request fails.

------------------------------------------------------------------------

#### New Behavior (Using Object)

##### Single Link Example

``` http
POST /api/Product
```

``` json
{
  "name": "Iphone",
  "brand": {
    "name": "Apple"
  }
}
```

##### Processing Logic

For each provided linked object:

1.  The system searches using the provided fields.
2.  If found --- links existing record.
3.  If not found --- creates a new record.
4.  Links the record to the main entity.

------------------------------------------------------------------------

#### Multiple Link Support

The feature supports:

-   Multiple independent link fields
-   Collection (multi-value) link fields

##### Example

``` http
POST /api/Product
```

``` json
{
  "name": "Iphone",
  "brand": {
    "name": "Apple"
  },
  "color": {
    "name": "green"
  },
  "colors": [
    { "name": "red" },
    { "name": "green" },
    { "name": "pink" }
  ]
}
```

##### Behavior

-   `brand` → single link
-   `color` → another single link
-   `colors` → multi-link (array)

For array fields:

-   Each object is processed independently
-   Each record is searched
-   Created if not found
-   Then linked

------------------------------------------------------------------------

#### Matching Rules

The provided object fields are used for:

-   Searching existing records
-   Creating new records (if not found)

Supported **only simple** field types inside linked objects like:

-   `string` (varchar)
-   `integer`
-   `boolean`
- etc.

------------------------------------------------------------------------

#### Limitations

##### 1. First-Level Linking Only

Nested linking is not supported.

Supported:

``` json
{
  "brand": {
    "name": "Apple"
  }
}
```

Not Supported:

``` json
{
  "brand": {
    "name": "Apple",
    "country": {
      "name": "USA"
    }
  }
}
```

Only one level of link resolution is allowed.

------------------------------------------------------------------------


###  File Upload

You can upload files to AtroCore through the `File` entity using one of three methods, each requiring a different input format. In all cases, you must create a `File` entity.

#### Upload by Base64 Content

This method is suitable for smaller files. The file's content is encoded in Base64 and sent directly in the request body.

**Endpoint:** `POST /api/File`

**Payload:**

* **`id`**: (Optional) The unique file ID. If not provided, one will be generated.
* **`name`**: (Required) The name of the file, including its extension (e.g., `"Test.txt"`).
* **`fileContents`**: (Required) The Base64-encoded file data. The format must be `data:{{mimeType}};base64,{{base64EncodedContent}}`.

**Example:**
```http request
POST /api/File HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ****************************
Content-Type: application/json
:
{
  "id": "a99060ec2fc0ddad2",
  "name": "Test.txt",
  "fileContents": "data:text/plain;base64,MTEx"
}
```

#### Upload by URL

This method is useful for uploading files that are already hosted elsewhere. The system will download the file from the provided URL.

**Endpoint:** `POST /api/File`

**Payload:**

* **`id`**: (Optional) The unique file ID.
* **`name`**: (Required) The file name.
* **`url`**: (Required) The public URL of the file to be uploaded.

**Example:**
```http request
POST /api/File HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ****************************
Content-Type: application/json
:
{
  "id": "a62860ec2fc0ddete",
  "name": "picsum.txt",
  "url": "https://picsum.photos/200/300"
}
```

#### Upload by Chunks (for Large Files)

For very large files, you must split the file into smaller pieces (chunks) and upload them individually. This process can be done asynchronously.

**Endpoint:** `POST /api/File`

**Payload:**

* **`id`**: (Required) The file's unique ID. This ID must be consistent for all chunks of the same file.
* **`name`**: (Required) The file name.
* **`fileUniqueHash`**: (Required) A unique identifier for the entire file, distinct from the File entity ID.
* **`start`**: (Required) The starting byte position of the current chunk.
* **`piece`**: (Required) The Base64-encoded chunk data. The format must be `data:application/octet-stream;base64,{{base64EncodedContent}}`.
* **`piecesCount`**: (Required) The total number of chunks for the file.

**Example:**
```http request
POST /api/File HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer *******************
Content-Type: application/json
:
{
  "id": "a99060ec2fc0dda33",
  "name": "some.pdf",
  "fileUniqueHash": "22551854",
  "start": 0,
  "piece": "data:application/octet-stream;base64,I4hYADzRed08...",
  "piecesCount": 2
}
```

**Response Handling:**

* **Partial Upload:** If the response contains a `chunks` array, it means the chunk was successfully uploaded but the file is not yet complete.
  ```json
  {
    "chunks": [
      "0",
      "2097152",
      "4194304",
      "6291456"
    ]
  }
  ```
* **Complete Upload:** When the last chunk is successfully uploaded, the response will include and `id` and `name`, confirming the complete file has been created.
  ```json
  {
    "id": "acd7de2808e90041c",
    "name": "test.pdf",
    "chunks": [
      "0",
      "2097152",
      "4194304",
      "6291456"
    ]
  }
  ```

**JavaScript Example for Chunking:**

The following JavaScript code demonstrates how to split a file into 2 MB chunks and prepare them for upload.

```js
function slice(file, start, end) {
    const sliceFn = file.slice || file.mozSlice || file.webkitSlice;
    return sliceFn.call(file, start, end);
}

function createFilePieces(file, chunkSize, pieces) {
    const piecesCount = Math.ceil(file.size / chunkSize);
    let start = 0;
    for (let i = 0; i < piecesCount; i++) {
        const end = Math.min(start + chunkSize, file.size);
        pieces.push({ start: start, piece: slice(file, start, end), piecesCount });
        start = end;
    }
}

function upload() {
    const files = document.getElementById('fileInput').files;
    if (!files[0]) {
        alert('Please select a file.');
        return;
    }

    const inputFile = files[0];
    const chunkSize = 2 * 1024 * 1024; // 2 MB

    const pieces = [];
    createFilePieces(inputFile, chunkSize, pieces);

    if (pieces.length < 2) {
        alert('File is too small for chunking.');
        return;
    }

    // Generate a unique ID for the file and a hash for all chunks
    const fileId = "a99060ec2fc0dda33";
    const fileHash = "22551854";

    pieces.forEach(item => {
        const reader = new FileReader();
        reader.readAsDataURL(item.piece);
        reader.onloadend = () => {
            const uploadPayload = {
                id: fileId,
                name: inputFile.name,
                fileUniqueHash: fileHash,
                start: item.start,
                piece: reader.result,
                piecesCount: item.piecesCount
            };

            // Use fetch to send the payload to the API
            fetch('https://demo.atropim.com/api/File', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Authorization': 'Bearer ***************************' // Replace with your actual access token
                },
                body: JSON.stringify(uploadPayload)
            })
                .then(response => response.json())
                .then(data => {
                    console.log('Chunk uploaded successfully:', data);
                })
                .catch(error => {
                    console.error('Error uploading chunk:', error);
                });
        };
    });
}
```
### Creating Public URLs for Files

To create a publicly accessible URL for a file, you must create a **Sharing** entity. This entity acts as a key that links a specific file to a public download or view URL.

-----

#### Step-by-Step Guide

1.  **Identify the file**: You need the unique identifier (`fileId`) of the file you wish to share.

2.  **Create a Sharing entity**: Make a `POST` request to the `/api/Sharing` endpoint. The request body must be in JSON format and contain at least the `fileId` of the file. You can also provide a `name` to help identify the sharing record.

    **Example Request:**

    ```http
    POST /api/Sharing HTTP/1.1
    Host: your-instance.com
    Authorization: Bearer ***************
    Content-Type: application/json
    Content-Length: 47

    {
        "name": "My public version",
        "fileId": "a62860ec2fc0ddete"
    }
    ```

3.  **Process the response**: If the request is successful, the API will return a JSON object containing details about the newly created **Sharing** entity. The publicly accessible URL is provided in the **`link`** property of this response.

    **Example Response:**

    ```json
    {
        "id": "a01k5c597f5ef1s75edb6gkcbh0",
        "name": "My public version",
        "deleted": false,
        "active": true,
        "available": true,
        "link": "https://your-instance.com/sharings/a01k5c597f5ef1s75edb6gkcbh0.txt",
        "viewLink": "https://your-instance.com/sharings/a01k5c597f5ef1s75edb6gkcbh0.txt?view=1",
        "fileId": "a62860ec2fc0ddete",
        "fileName": "Test1.txt",
        "filePathsData": {
            "download": "https://your-instance.com/downloads/a62860ec2fc0ddete.",
            "thumbnails": {
                "small": null,
                "medium": null,
                "large": null
            }
        },
        "createdAt": "2025-09-17 15:39:24",
        "modifiedAt": "2025-09-17 15:39:24",
        "createdById": "1",
        "modifiedById": "1",
        "modifiedByName": "Admin"
    }
    ```

The URL returned in the **`link`** field is now public. You can share it for direct downloads or use it to embed files on external websites.

For more advanced options and parameters, such as controlling link expiry or setting a password, please refer to the [Sharing API documentation](https://demo.atropim.com/apidocs/#/Sharing/createSharingItem).

### Working with Attributes

In our system, **attributes** are optional virtual fields that extend core entity fields. Attributes can be enabled or disabled per entity type via the `Has Attributes` setting.

There are two ways to work with attributes via the REST API:

1. **Simple endpoints** (recommended) — dedicated endpoints per entity record, fully described in the OpenAPI schema
2. **Flattened format** (advanced) — attributes embedded directly into the entity record payload

By default, attributes are **not included** in entity responses. You must either use the simple endpoints or the `Flatten-Attributes` header to access them.

---

#### Simple Endpoints (Recommended)

The recommended way to work with attributes is via dedicated endpoints. These are available for any entity with attributes enabled and are fully described in the [OpenAPI schema](https://demo.atropim.com/apidocs).

##### Get Attribute Values

Returns all attribute values assigned to a record.

```http
GET /api/Product/{id}/attributeValues HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
```

Response:
```json
[
  {
    "attributeId": "a01...",
    "type": "text",
    "value": "Some text",
    "required": false,
    "visible": true,
    "readOnly": false,
    "protected": false
  },
  {
    "attributeId": "a02...",
    "type": "float",
    "value": 100,
    "valueUnitId": "usd",
    "valueUnitName": "USD",
    "required": true,
    "visible": true,
    "readOnly": false,
    "protected": false
  }
]
```

##### Add Attributes

Assigns one or more attributes to a record without setting values.

```http
POST /api/Product/{id}/addAttributes HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
Content-Type: application/json

{
  "attributeIds": ["a01...", "a02..."]
}
```

Response:
```json
true
```

##### Upsert Attribute Values

Creates or updates attribute values for a record. Only the attributes specified are affected; all others remain unchanged.

```http
POST /api/Product/{id}/upsertAttributeValues HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
Content-Type: application/json

[
  {
    "attributeId": "a01...",
    "value": "Updated text"
  },
  {
    "attributeId": "a02...",
    "value": 150,
    "valueUnitId": "usd"
  }
]
```

Response:
```json
true
```

##### Delete Attribute Values

Removes one or more attribute assignments from a record.

```http
DELETE /api/Product/{id}/attributeValues HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
Content-Type: application/json

{
  "attributeIds": ["a01...", "a02..."]
}
```

Response:
```json
{
  "count": 2,
  "errors": []
}
```

---

#### Flattened Format (Advanced)

For advanced use cases, attributes can be retrieved and updated as part of the entity record payload using the `Flatten-Attributes: true` header. This approach is more complex but offers greater flexibility for bulk operations and integrations that require full entity payloads.

> This approach is not reflected in the OpenAPI schema. Use the simple endpoints above unless you have a specific reason to use this format.

##### Attribute Basics

Each attribute is stored with a unique internal ID and a **system name** (required). The system name is used as the key name for the virtual field in API responses.

An attribute may generate **multiple virtual fields** depending on its type. For example, a price attribute with a unit might result in a float field (e.g., `priceAmount`), a unit ID field (e.g., `priceAmountUnitId`), a unit name field, and additional supporting fields.

##### Reading with Flattened Format

Use the `Flatten-Attributes: true` header to flatten all attribute values directly into the entity object as virtual fields.

```http
GET /api/Product/a01jz56xg5xe09abkmfg4dr0kvj HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
Flatten-Attributes: true
```

Response:
```json
{
  "id": "a01jz56xg5xe09abkmfg4dr0kvj",
  "name": "Example Product",
  "headlineText": "Some text",
  "priceAttr": 100,
  "priceAttrUnitId": "usd",
  "priceAttrUnitName": "USD",
  "attributesDefs": {
    "headlineText": {
      "attributeId": "a01...",
      "label": "Main headline text",
      "type": "text"
    },
    "priceAttr": {
      "attributeId": "a02...",
      "type": "float",
      "measureId": "currency"
    }
  }
}
```

##### `attributesDefs` Field

When using the flattened format, the response includes an `attributesDefs` object describing each virtual field. Keys correspond to virtual field names; values provide metadata such as `type`, `attributeId`, `label`, and more. In collection responses the metadata is minimized for performance; in single-record responses full metadata is returned.

##### Querying Attributes in Collections

Use `allAttributes=true` to include all attributes for each item:

```http
GET /api/Product?select=name&maxSize=1&allAttributes=true HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
Flatten-Attributes: true
```

Use the `attributes` parameter to load only specific attributes by ID:

```http
GET /api/Product?select=name&attributes=a01jzmpz4cze5da1gs5gq2shr4j,a01jz83qe81ebwsq2rfhpfvc2sp HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
Flatten-Attributes: true
```

##### Updating with Flattened Format

Update attributes like regular fields in a PATCH request:

```http
PATCH /api/Product/a01jz56xg5xe09abkmfg4dr0kvj HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
Flatten-Attributes: true

{
  "headlineText": "Updated text",
  "priceAttr": 150
}
```

##### Adding Attributes with Flattened Format

Use `__attributes` with an array of attribute IDs or codes to assign attributes to a record:

```http
PATCH /api/Product/a01jz56xg5xe09abkmfg4dr0kvj HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
Flatten-Attributes: true

{
  "__attributes": ["a01...", "a02..."]
}
```

`__attributes` accepts both attribute IDs and codes, and they may be mixed in the same array.

With `Flatten-Attributes: true`, you can pass an object instead of a raw ID. The system will find an existing record matching the given fields and link it, or create and link a new one if no match is found.

> **Restrictions:** Only single-link attributes are supported. Matching and creation use simple field types only (`string`, `integer`, `boolean`, etc.). Nested objects within the linked record are not processed.

#### Approach Comparison

| Action | Simple Endpoints | Flattened Format |
|---|---|---|
| Read attributes | `GET /{id}/attributeValues` | `Flatten-Attributes: true` on GET |
| Add attributes | `POST /{id}/addAttributes` | Add IDs or codes to `__attributes` in PATCH |
| Update attribute | `POST /{id}/upsertAttributeValues` | Include field with new value in PATCH |
| Remove attribute | `DELETE /{id}/attributeValues` | — |
| Visible in OpenAPI | ✅ Yes | ❌ No |


#### Summary

- Attributes are optional virtual fields, enabled per entity via the `Has Attributes` setting.
- By default, attributes are **not included** in entity responses.
- Use the **simple endpoints** (`/attributeValues`, `/addAttributes`, `/upsertAttributeValues`) for the recommended integration approach — these are fully described in the OpenAPI schema.
- Use the **flattened format** only for advanced use cases — this approach is not in the OpenAPI schema and is documented here only.
- One attribute may produce multiple virtual fields (value, unit, etc.).
- Each attribute has a required **system name**, which is used as the key name for its virtual field(s).
- Attributes not mentioned in an update request remain unchanged.
- To add attributes in flattened format, use `__attributes` with an array of attribute codes or IDs.


## The `With-Meta` Header

The `With-Meta` request header instructs the API to enrich every entity in the response with a `_meta` object. This object provides contextual information that would otherwise require additional API calls — such as the actions available for the record, full data of linked options, and audit delegation details.

The header is accepted on the following endpoints:

- `GET /{Entity}` — list of records
- `GET /{Entity}/{id}` — single record
- `PATCH /{Entity}/{id}` — update (in the response)
- `GET /entityRelation?entityName={Entity}&id={id}&link={link}` — linked records

**Accepted values:** `true` or `1`.

```http
GET /api/Product HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
With-Meta: true
```

---

### The `With-Meta-Groups` Header

`With-Meta: true` returns every category of `_meta`. The `With-Meta-Groups` header limits `_meta` to the listed categories, given as a comma-separated list. The categories not listed are not only left out of the response — they are not calculated at all, so a client that needs a part of `_meta` does not pay for the rest of it.

```http
GET /api/Product HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
With-Meta-Groups: availableActions, linkOptions
```

- The header turns `_meta` on by itself, `With-Meta` is not needed along with it.
- An empty header (`With-Meta-Groups:`) turns `_meta` off, the same as `With-Meta: false`.
- Without the header, every category is returned, as with `With-Meta: true`.
- Category names are case-sensitive. An unknown name is ignored.

Ask only for the categories your client uses: `availableActions`, for example, runs an ACL check on every record of a list, which is significant on large lists.


#### Full Records of Linked Fields: the `linkedRecords` Group

Without `select`, a link field returns only the ID and the name of the linked record (`<field>Id`, `<field>Name`), and a multiple link field returns `<field>Ids` and `<field>Names`. With `select`, these attributes have to be named: `select=id,<field>Id,<field>Name`. Naming the field itself (`select=id,<field>`) returns nothing for it. The `linkedRecords` group adds the full linked records, with all their fields and translations, to `_meta.linkedRecords`. The fields are listed by the `Meta-Linked-Fields` header, a comma-separated list of field names and attribute system names:

```http
GET /api/Product?select=name&attributes=a01jzmpz4cze5da1gs5gq2shr4j HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
Flatten-Attributes: true
With-Meta-Groups: linkedRecords
Meta-Linked-Fields: brand, measuringTube
```

Response:
```json
{
  "list": [
    {
      "id": "a01jz56xg5xe09abkmfg4dr0kvj",
      "name": "Example Product",
      "brandId": "a01j96c5ckye6fsvw6vza9e5an6",
      "brandName": "Example Brand",
      "measuringTubeId": "a01k2hr5hwqe0z9c067vgakyv4n",
      "measuringTubeName": "Austenitic stainless steel",
      "_meta": {
        "linkedRecords": {
          "brand": {
            "id": "a01j96c5ckye6fsvw6vza9e5an6",
            "name": "Example Brand",
            "code": "EXAMPLE"
          },
          "measuringTube": {
            "id": "a01k2hr5hwqe0z9c067vgakyv4n",
            "code": "EV000494",
            "name": "Austenitic stainless steel",
            "nameDeDe": "Austenitischer Edelstahl"
          }
        }
      }
    }
  ]
}
```

- A link field or attribute gives the record, or `null` when it is empty. A multiple link field or attribute gives a list of records, empty when there are none.
- `Meta-Linked-Fields: *` returns every link field and every loaded link and multiple link attribute. A multiple link field has to be listed by its name, as the IDs of its records are loaded with an additional query. Without the header, the group is empty.
- An attribute has to be loaded as well, with `attributes=<ids>` or `allAttributes=true`, and is listed by its system name.
- It works for a single record (`GET /api/Product/{id}`) the same way as for a list. The linked records of a list are loaded with one query per linked entity, so the number of queries does not depend on the number of records.
- The group works for the link and multiple link fields of every entity that returns `_meta`. Attributes are available for the entities that have them (Base and Hierarchy types). Only the linked entities the user may read are returned.

---

### The `_meta` Object Structure

When `With-Meta: true` is sent, each entity in the response includes a `_meta` property. The object is organized into named categories.

> **Note:** The categories described below reflect the current state of the system. As AtroCore evolves, new categories may be added to `_meta` by the core or by installed modules. Treat this as a living structure — do not assume the list below is exhaustive, and design your client to gracefully ignore unknown categories.

```json
{
  "id": "a01jz56xg5xe09abkmfg4dr0kvj",
  "name": "Example Product",
  "_meta": {
    "availableActions": {
      "edit": true,
      "delete": false,
      "stream": true
    },
    "linkOptions": {
      "status": {
        "id": "a01...",
        "code": "active",
        "name": "Active",
        "color": "#3bbb5f"
      }
    }
  }
}
```

---

### `_meta.availableActions`

Tells, for each action, whether it is available for this specific record to the **current authenticated user**, i.e. whether the client shows the action button. The backend takes everything into account — the ACL of the user, the state of the record and the business rules — so the client relies on the value as is and does not make additional permission-check requests.

The keys are action names. The base ones are listed below, entities and modules add their own actions (`installPackage`, `consolidate`, `cancelExportJob`, etc.).

| Key | Type | Description                                                                         |
|-----|------|-------------------------------------------------------------------------------------|
| `edit` | boolean | Whether the record can be edited                                              |
| `delete` | boolean | Whether the record can be deleted                                           |
| `stream` | boolean | Whether the stream of the record can be read/edited                         |
| `unlink` | boolean | Whether the record can be unlinked *(only in linked-record responses)*      |

**Example — list response with available actions:**

```http
GET /api/Product?select=id,name&maxSize=2 HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
With-Meta: true
```

```json
{
  "total": 60,
  "list": [
    {
      "id": "a01...",
      "name": "Product A",
      "_meta": {
        "availableActions": {
          "edit": true,
          "delete": true,
          "stream": true
        }
      }
    },
    {
      "id": "a02...",
      "name": "Product B",
      "_meta": {
        "availableActions": {
          "edit": false,
          "delete": false,
          "stream": true
        }
      }
    }
  ]
}
```

---

### `_meta.linkOptions`

Populated for `Link` and `Multiple link` fields whose related entity has a `color` field, such as **`List Option`**. Instead of returning only the ID(s), the full option object(s) are embedded in `_meta.linkOptions`, keyed by field name.

This eliminates the need to fetch option data separately.

```json
{
  "id": "a01...",
  "name": "Example Product",
  "_meta": {
    "linkOptions": {
      "status": {
        "id": "a01k5...",
        "code": "active",
        "name": "Active",
        "color": "#3bbb5f",
        "sortOrder": 1
      },
      "tags": [
        { "id": "b01...", "code": "new", "name": "New", "color": "#ff9900" },
        { "id": "b02...", "code": "sale", "name": "Sale", "color": "#e53935" }
      ]
    }
  }
}
```

- For a **single-link** field, the value is a single option object.
- For a **multi-link** field, the value is an array of option objects.

---

### `_meta.audit`

Populated only when the user who created or last modified the record was acting under a **delegated session** (i.e., a user was acting on behalf of another). In standard cases this category is absent.

When present, it provides the real actor and delegator for `createdBy` and/or `modifiedBy`:

```json
{
  "id": "a01...",
  "name": "Example Product",
  "_meta": {
    "audit": {
      "modifiedBy": {
        "actor": {
          "id": "usr_001",
          "name": "Alice",
          "isSystem": false
        },
        "delegator": {
          "id": "usr_002",
          "name": "Bob",
          "isSystem": false
        }
      }
    }
  }
}
```

> In this example, Bob initiated the action and Alice performed it on his behalf.

---

### `_meta.locked`

Populated for the entities with field value locking enabled. `loaded` tells that the locks of the record are loaded, `fields` lists the locked fields, keyed by field name. `fields` is always an object, an empty one when no field is locked.

```json
{
  "id": "a01...",
  "name": "Example Product",
  "_meta": {
    "locked": {
      "loaded": true,
      "fields": {
        "name": true,
        "description": true
      }
    }
  }
}
```

---

### `_meta.state`

The state of the record in a context it is shown in. For now it is populated for the items of a cluster, in the linked records of the cluster:

| Key | Type | Description |
|-----|------|-------------|
| `consolidated` | boolean | Whether the item is consolidated into the cluster |
| `golden` | boolean | Whether the item is the golden record of the cluster |

---

### `_meta.relationRecord`

Populated in linked-record responses (`GET /entityRelation`) for the links that have a relation entity, i.e. many-to-many links. It holds the record of the relation joining the linked record with the parent one — the fields of the relation itself, such as `sorting` or `isMainImage` of a product file.

```json
{
  "id": "01a11f86-...",
  "name": "product1.xlsx",
  "_meta": {
    "relationRecord": {
      "id": "01a18283-...",
      "fileId": "01a11f86-...",
      "productId": "01a11ad9-...",
      "isMainImage": false,
      "sorting": 120659828
    }
  }
}
```

---

### Summary

The table below lists the currently known `_meta` categories. This list will grow as the system evolves — modules and future core updates may introduce additional categories.

| Category | When populated                                                            | Purpose |
|----------|---------------------------------------------------------------------------|---------|
| `availableActions` | Always (when header is sent)                                         | Whether each action (edit, delete, stream, unlink, etc.) is available for the record |
| `linkOptions` | When record has `Link` / `Multiple link` fields pointing to an entity with `color` | Full option objects (id, name, color, description) |
| `linkedRecords` | When the `Meta-Linked-Fields` header lists link or multiple link fields or attributes | Full records of the linked fields, keyed by the field name |
| `audit` | When a delegated session was involved                                     | Real actor and delegator for createdBy/modifiedBy |
| `locked` | For the entities with field value locking enabled                        | Whether the locks are loaded and the lock of each field |
| `state` | For the items of a cluster, in the linked records of the cluster          | Whether the item is consolidated and whether it is the golden record |
| `relationRecord` | In linked-record responses of many-to-many links                    | The record of the relation joining the linked record with the parent one |
| `subtypeFields` | In lists, when the `subtypeFields` parameter is sent                  | The requested fields of the subtype of each record |
| *(future)* | Varies                                                                    | Additional categories may be added by modules or core updates |

The category names are the values accepted by the [`With-Meta-Groups`](#the-with-meta-groups-header) header.

---

## The `language` Header

When multilingual support is enabled on an AtroCore instance, the API can return data in a specific language using the `language` request header. This header is available on the following endpoints:

- `GET /{Entity}` — list of records
- `GET /{Entity}/{id}` — single record
- `GET /entityRelation?entityName={Entity}&id={id}&link={link}` — linked records
- `GET /{Entity}/{id}/attributeValues` — attribute values

**Accepted values:** Any language code configured in the instance (e.g., `de_DE`, `fr_FR`, `es_ES`). The available values are listed in the OpenAPI schema as an enum for this parameter.

> This header is only present in the OpenAPI schema when multilingual support is active on the instance.

### Behavior

When the `language` header is present:

1. All **language-specific variant fields** are removed from the response (e.g., `nameDeDE`, `nameFrFR`, `descriptionEsEs`).
2. The **main field** (e.g., `name`, `description`) contains the value for the requested language instead of the default language value.

This simplifies client-side handling — instead of selecting a specific language field from the response, the client always reads the main field and controls the language via the header.

**Example — request data in German:**

```http
GET /api/Product/a01jz56xg5xe09abkmfg4dr0kvj HTTP/1.1
Host: demo.atropim.com
Authorization: Bearer ***************
language: de_DE
```

**Without the header**, a multilingual response might look like:

```json
{
  "id": "a01jz56xg5xe09abkmfg4dr0kvj",
  "name": "Example Product",
  "nameDeDE": "Beispielprodukt",
  "nameFrFR": "Exemple de produit"
}
```

**With `language: de_DE`**, the response becomes:

```json
{
  "id": "a01jz56xg5xe09abkmfg4dr0kvj",
  "name": "Beispielprodukt"
}
```

The same behavior applies to multilingual **attributes** — language-specific value variants are removed and the main `value` field contains the value for the requested language.

---

## Undocumented or Partially Documented Endpoints

While we strive to provide comprehensive and up-to-date documentation for all available REST API endpoints, there may still be actions or endpoints that are either undocumented or documented only partially. This is an active area of improvement, and we continuously work to close these gaps and ensure complete coverage.

Our application is fully API-centric—every interaction within the system is ultimately driven by API calls. Therefore, if you notice that a particular action available through the user interface is not clearly reflected in the API documentation, you may be able to identify the underlying request yourself.

To investigate:
1. Open your browser's Developer Tools (`F12` or `Ctrl+Shift+I`).
2. Navigate to the **Network** tab.
3. Perform the desired action within the UI.
4. Observe which HTTP request(s) are triggered by the frontend.
5. Analyze the endpoint, method (GET, POST, etc.), payload, and response to understand the API interaction.

> The system sends a high volume of requests, including background polling and realtime communication. For example:
- `/data/publicData.json` is a regularly triggered request essential for frontend-backend synchronization.
- `/listening/entity/Product/{id}.json` facilitates realtime updates.

Because of this ongoing activity, the Network tab may include many unrelated requests. It’s important to correctly identify the one you're interested in.

Use the filtering tools in Developer Tools to narrow your focus:
- Filter by HTTP method (e.g., only POST requests)
- **Specifically, we recommend filtering by `/api/` to isolate requests that interact with the REST API**—this helps exclude internal or non-REST traffic like configuration files and realtime listeners.
- Sort by timestamp or response status to locate requests triggered by direct UI actions

This technique enables developers to reverse-engineer undocumented API interactions and gain a deeper understanding of system behavior. If you discover helpful endpoints through this process, we encourage you to share them—your feedback helps improve our documentation and benefits the entire developer community.

Thank you for supporting a transparent and developer-first ecosystem.
