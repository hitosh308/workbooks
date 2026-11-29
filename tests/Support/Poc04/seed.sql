INSERT INTO members (id) VALUES (1),(2);
INSERT INTO preferences (member_id) VALUES (1),(2);
INSERT INTO qualifications (id) VALUES (1),(2);
INSERT INTO exams (qualification_id,exam_id) VALUES (1,1),(1,2),(2,1);
INSERT INTO problems (qualification_id,problem_id) VALUES (1,1),(1,2),(2,1);
INSERT INTO versions (qualification_id,problem_id,version_no,correct_choice,body)
VALUES (1,1,1,1,'original'),(1,1,2,2,'revised'),(1,1,3,3,'third'),(1,2,1,2,'second question'),(2,1,1,4,'other qualification');
INSERT INTO offerings (qualification_id,exam_id,problem_id,version_no)
VALUES (1,1,1,1),(1,1,2,1),(1,2,1,1),(2,1,1,1);
