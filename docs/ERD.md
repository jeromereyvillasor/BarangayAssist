# Entity-Relationship Diagram

This diagram is based on Figure 3.1 of the revised research documentation and extended with the supporting tables described in `DATABASE_DOCUMENTATION.md`. It renders on GitHub and in VS Code Markdown preview with Mermaid support.

```mermaid
erDiagram
    ROLES ||--o{ USERS : "assigned to"
    USERS ||--o{ PERSONNEL : "acts as"
    BARANGAYS ||--o{ OFFICES : "has (NULL = municipal)"
    OFFICES ||--o{ PERSONNEL : "employs"

    BARANGAYS ||--o{ CONCERNS : "location of"
    USERS |o--o{ CONCERNS : "submits (optional)"
    CONCERN_CATEGORIES |o--o{ CONCERNS : "final category"
    OFFICES |o--o{ CONCERNS : "final routing"
    USERS |o--o{ CONCERNS : "classified_by"

    CONCERNS ||--o{ ATTACHMENTS : "has"
    CONCERNS ||--o{ AI_CLASSIFICATIONS : "AI suggestion"
    CONCERN_CATEGORIES |o--o{ AI_CLASSIFICATIONS : "suggested category"
    OFFICES |o--o{ AI_CLASSIFICATIONS : "suggested office"
    USERS |o--o{ AI_CLASSIFICATIONS : "reviewed_by"

    CONCERNS ||--o{ ASSIGNMENTS : "assigned via"
    PERSONNEL ||--o{ ASSIGNMENTS : "receives"
    USERS ||--o{ ASSIGNMENTS : "confirmed_by"

    CONCERNS ||--o{ CONCERN_STATUS_HISTORY : "status log"
    USERS |o--o{ CONCERN_STATUS_HISTORY : "updated_by"

    CONCERN_CATEGORIES ||--o{ ROUTING_DESTINATIONS : "routes to"
    OFFICES ||--o{ ROUTING_DESTINATIONS : "receives"
    BARANGAYS |o--o{ ROUTING_DESTINATIONS : "scope"
    PERSONNEL |o--o{ ROUTING_DESTINATIONS : "default"

    BARANGAYS ||--o{ EVENT_REQUESTS : "venue barangay"
    USERS |o--o{ EVENT_REQUESTS : "submits (optional)"
    EVENT_REQUESTS ||--o{ EVENT_REQUEST_ATTACHMENTS : "has"
    EVENT_REQUESTS ||--o{ EVENT_REQUEST_HISTORY : "decision log"
    USERS |o--o{ EVENT_REQUEST_HISTORY : "reviewed_by"

    ROLES {
        tinyint role_id PK
        varchar role_key UK
        varchar role_name
    }
    USERS {
        int user_id PK
        tinyint role_id FK
        varchar full_name
        varchar email UK
        varchar password_hash
        enum account_status
    }
    BARANGAYS {
        smallint barangay_id PK
        varchar barangay_name UK
        enum status
    }
    OFFICES {
        smallint office_id PK
        smallint barangay_id FK
        varchar office_name
        enum status
    }
    PERSONNEL {
        int personnel_id PK
        int user_id FK
        smallint office_id FK
        varchar position
        enum status
    }
    CONCERN_CATEGORIES {
        smallint category_id PK
        varchar category_name UK
        varchar description
        enum status
    }
    ROUTING_DESTINATIONS {
        int routing_id PK
        smallint category_id FK
        smallint office_id FK
        smallint barangay_id FK
        int personnel_id FK
    }
    CONCERNS {
        int concern_id PK
        varchar reference_no UK
        int user_id FK
        smallint barangay_id FK
        smallint category_id FK
        smallint office_id FK
        text description
        varchar location
        varchar contact_number
        enum status
        int classified_by FK
        datetime submitted_at
    }
    ATTACHMENTS {
        int attachment_id PK
        int concern_id FK
        varchar file_path
        datetime uploaded_at
    }
    AI_CLASSIFICATIONS {
        int ai_id PK
        int concern_id FK
        enum result_status
        smallint suggested_category_id FK
        smallint suggested_office_id FK
        varchar suggested_route
        decimal confidence
        text explanation
        int reviewed_by FK
        datetime reviewed_at
    }
    ASSIGNMENTS {
        int assignment_id PK
        int concern_id FK
        int assigned_personnel_id FK
        int confirmed_by FK
        tinyint is_current
        datetime assigned_at
    }
    CONCERN_STATUS_HISTORY {
        int history_id PK
        int concern_id FK
        int updated_by FK
        enum previous_status
        enum new_status
        text remarks
        datetime updated_at
    }
    EVENT_REQUESTS {
        int event_request_id PK
        varchar reference_no UK
        int user_id FK
        smallint barangay_id FK
        varchar event_title
        varchar event_type
        text purpose
        date proposed_date
        time proposed_start_time
        varchar proposed_venue
        int expected_attendees
        enum status
    }
    EVENT_REQUEST_ATTACHMENTS {
        int attachment_id PK
        int event_request_id FK
        varchar file_path
        varchar original_name
        varchar mime_type
        int file_size
    }
    EVENT_REQUEST_HISTORY {
        int history_id PK
        int event_request_id FK
        int reviewed_by FK
        enum decision
        enum previous_status
        enum new_status
        text remarks
        boolean is_public
        datetime updated_at
    }
```

`LOGIN_ATTEMPTS` and `REFERENCE_SEQUENCES` are standalone supporting tables with no foreign keys, so they are omitted from the diagram. `REFERENCE_SEQUENCES` is currently unused (reference numbers are random).

`EVENT_REQUEST_HISTORY.is_public` and the `internal_note` decision were added in Phase 7 by migration `2026_11_05_100001_add_visibility_to_event_request_history`. Internal notes (`is_public = false`) are visible only to authorized staff.
